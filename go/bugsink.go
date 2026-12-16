package bugsink

import (
	"bytes"
	"context"
	"crypto/rand"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log"
	"net/http"
	"net/url"
	"os"
	"reflect"
	"runtime"
	"strings"
	"sync"
	"time"
)

const (
	sdkName    = "bugsink-lite-client.go"
	sdkVersion = "0.1.0"
	maxPending = 30
	maxCauses  = 5
	maxFrames  = 60
)

type Options struct {
	Dsn         string
	Environment string
	Release     string
	ServerName  string
	Tags        map[string]string
	Timeout     time.Duration
}

type User struct {
	ID       string `json:"id,omitempty"`
	Email    string `json:"email,omitempty"`
	Username string `json:"username,omitempty"`
}

type Context struct {
	Level       string
	Tags        map[string]string
	Extra       map[string]any
	User        *User
	Fingerprint []string
}

type frame struct {
	Function string `json:"function,omitempty"`
	Module   string `json:"module,omitempty"`
	Filename string `json:"filename,omitempty"`
	AbsPath  string `json:"abs_path,omitempty"`
	Lineno   int    `json:"lineno,omitempty"`
	InApp    bool   `json:"in_app"`
}

type exceptionValue struct {
	Type       string         `json:"type"`
	Value      string         `json:"value"`
	Stacktrace map[string]any `json:"stacktrace,omitempty"`
	Mechanism  map[string]any `json:"mechanism,omitempty"`
}

type client struct {
	options  Options
	dsn      string
	key      string
	endpoint string
	http     *http.Client
	pending  sync.WaitGroup
	mu       sync.Mutex
	inFlight int
}

var (
	current *client
	guard   sync.RWMutex
)

func Init(options Options) error {
	if options.Dsn == "" {
		options.Dsn = os.Getenv("SENTRY_DSN")
	}
	if options.Environment == "" {
		options.Environment = os.Getenv("SENTRY_ENVIRONMENT")
	}
	if options.Environment == "" {
		options.Environment = "production"
	}
	if options.Release == "" {
		options.Release = os.Getenv("SENTRY_RELEASE")
	}
	if options.ServerName == "" {
		options.ServerName, _ = os.Hostname()
	}
	if options.Timeout == 0 {
		options.Timeout = 5 * time.Second
	}
	guard.Lock()
	defer guard.Unlock()
	current = nil
	if options.Dsn == "" {
		return nil
	}
	parsed, err := url.Parse(options.Dsn)
	if err != nil {
		return err
	}
	segments := strings.Split(strings.Trim(parsed.Path, "/"), "/")
	projectID := segments[len(segments)-1]
	if parsed.User == nil || parsed.User.Username() == "" || projectID == "" {
		return errors.New("invalid DSN")
	}
	base := strings.Join(segments[:len(segments)-1], "/")
	if base != "" {
		base = "/" + base
	}
	current = &client{
		options:  options,
		dsn:      options.Dsn,
		key:      parsed.User.Username(),
		endpoint: fmt.Sprintf("%s://%s%s/api/%s/envelope/", parsed.Scheme, parsed.Host, base, projectID),
		http:     &http.Client{Timeout: options.Timeout},
	}
	return nil
}

func active() *client {
	guard.RLock()
	defer guard.RUnlock()
	return current
}

func eventID() string {
	buffer := make([]byte, 16)
	_, _ = rand.Read(buffer)
	return hex.EncodeToString(buffer)
}

func stacktrace(skip int) map[string]any {
	pcs := make([]uintptr, maxFrames)
	count := runtime.Callers(skip, pcs)
	iterator := runtime.CallersFrames(pcs[:count])
	var frames []frame
	for {
		item, more := iterator.Next()
		module, function := splitFunction(item.Function)
		frames = append(frames, frame{
			Function: function,
			Module:   module,
			Filename: item.File,
			AbsPath:  item.File,
			Lineno:   item.Line,
			InApp:    !strings.HasPrefix(module, "runtime") && !strings.Contains(item.File, "/go/pkg/mod/") && !strings.Contains(item.File, "/src/runtime/") && !strings.HasPrefix(module, "net/") && !strings.Contains(module, "bugsink-lite-client"),
		})
		if !more {
			break
		}
	}
	for left, right := 0, len(frames)-1; left < right; left, right = left+1, right-1 {
		frames[left], frames[right] = frames[right], frames[left]
	}
	if len(frames) == 0 {
		return nil
	}
	return map[string]any{"frames": frames}
}

func splitFunction(name string) (string, string) {
	slash := strings.LastIndex(name, "/")
	dot := strings.Index(name[slash+1:], ".")
	if dot < 0 {
		return "", name
	}
	return name[:slash+1+dot], name[slash+1+dot+1:]
}

func typeName(err error) string {
	kind := reflect.TypeOf(err)
	for kind.Kind() == reflect.Pointer {
		kind = kind.Elem()
	}
	if kind.Name() == "" {
		return reflect.TypeOf(err).String()
	}
	return kind.String()
}

func (c *client) event(level string, fields map[string]any, ctx Context) map[string]any {
	if ctx.Level != "" {
		level = ctx.Level
	}
	tags := map[string]string{}
	for key, value := range c.options.Tags {
		tags[key] = value
	}
	for key, value := range ctx.Tags {
		tags[key] = value
	}
	event := map[string]any{
		"event_id":    eventID(),
		"timestamp":   float64(time.Now().UnixMicro()) / 1e6,
		"platform":    "go",
		"level":       level,
		"environment": c.options.Environment,
		"server_name": c.options.ServerName,
		"tags":        tags,
		"contexts": map[string]any{
			"runtime": map[string]string{"name": "go", "version": runtime.Version()},
			"os":      map[string]string{"name": runtime.GOOS},
		},
		"sdk": map[string]string{"name": sdkName, "version": sdkVersion},
	}
	if c.options.Release != "" {
		event["release"] = c.options.Release
	}
	if len(ctx.Extra) > 0 {
		event["extra"] = ctx.Extra
	}
	if ctx.User != nil && (ctx.User.ID != "" || ctx.User.Email != "" || ctx.User.Username != "") {
		event["user"] = ctx.User
	}
	if len(ctx.Fingerprint) > 0 {
		event["fingerprint"] = ctx.Fingerprint
	}
	for key, value := range fields {
		event[key] = value
	}
	return event
}

func (c *client) send(event map[string]any) {
	c.mu.Lock()
	if c.inFlight >= maxPending {
		c.mu.Unlock()
		return
	}
	c.inFlight++
	c.mu.Unlock()
	c.pending.Add(1)
	go func() {
		defer func() {
			c.mu.Lock()
			c.inFlight--
			c.mu.Unlock()
			c.pending.Done()
		}()
		header, _ := json.Marshal(map[string]any{
			"event_id": event["event_id"],
			"dsn":      c.dsn,
			"sent_at":  time.Now().UTC().Format(time.RFC3339Nano),
			"sdk":      map[string]string{"name": sdkName, "version": sdkVersion},
		})
		payload, err := json.Marshal(event)
		if err != nil {
			log.Print("[bugsink] encode failed: ", err)
			return
		}
		body := bytes.Join([][]byte{header, []byte(`{"type":"event"}`), payload}, []byte("\n"))
		request, err := http.NewRequestWithContext(context.Background(), http.MethodPost, c.endpoint, bytes.NewReader(body))
		if err != nil {
			log.Print("[bugsink] send failed: ", err)
			return
		}
		request.Header.Set("Content-Type", "application/x-sentry-envelope")
		request.Header.Set("X-Sentry-Auth", fmt.Sprintf("Sentry sentry_version=7, sentry_key=%s, sentry_client=%s/%s", c.key, sdkName, sdkVersion))
		response, err := c.http.Do(request)
		if err != nil {
			log.Print("[bugsink] send failed: ", err)
			return
		}
		defer response.Body.Close()
		if response.StatusCode >= 300 {
			detail, _ := io.ReadAll(io.LimitReader(response.Body, 200))
			log.Printf("[bugsink] send failed %d %s", response.StatusCode, detail)
			return
		}
		_, _ = io.Copy(io.Discard, io.LimitReader(response.Body, 4096))
	}()
}

func exceptionValues(err error, trace map[string]any, mechanism map[string]any) []exceptionValue {
	var values []exceptionValue
	for cursor := err; cursor != nil && len(values) < maxCauses; cursor = errors.Unwrap(cursor) {
		value := exceptionValue{Type: typeName(cursor), Value: cursor.Error(), Mechanism: map[string]any{"type": "chained", "handled": true}}
		values = append([]exceptionValue{value}, values...)
	}
	if len(values) > 0 {
		last := len(values) - 1
		values[last].Stacktrace = trace
		values[last].Mechanism = mechanism
	}
	return values
}

func captureError(err error, skip int, mechanism map[string]any, contexts []Context) string {
	c := active()
	if c == nil || err == nil {
		return ""
	}
	var ctx Context
	if len(contexts) > 0 {
		ctx = contexts[0]
	}
	values := exceptionValues(err, stacktrace(skip), mechanism)
	event := c.event("error", map[string]any{"exception": map[string]any{"values": values}}, ctx)
	c.send(event)
	return event["event_id"].(string)
}

func CaptureException(err error, contexts ...Context) string {
	return captureError(err, 4, map[string]any{"type": "generic", "handled": true}, contexts)
}

func CaptureMessage(message string, contexts ...Context) string {
	c := active()
	if c == nil {
		return ""
	}
	var ctx Context
	if len(contexts) > 0 {
		ctx = contexts[0]
	}
	event := c.event("info", map[string]any{"message": map[string]string{"formatted": message}}, ctx)
	c.send(event)
	return event["event_id"].(string)
}

func Recover(contexts ...Context) {
	value := recover()
	if value == nil {
		return
	}
	err, ok := value.(error)
	if !ok {
		err = fmt.Errorf("%v", value)
	}
	var ctx Context
	if len(contexts) > 0 {
		ctx = contexts[0]
	}
	if ctx.Level == "" {
		ctx.Level = "fatal"
	}
	captureError(err, 5, map[string]any{"type": "panic", "handled": false}, []Context{ctx})
	Flush(2 * time.Second)
	panic(value)
}

func Flush(timeout time.Duration) bool {
	c := active()
	if c == nil {
		return true
	}
	done := make(chan struct{})
	go func() {
		c.pending.Wait()
		close(done)
	}()
	select {
	case <-done:
		return true
	case <-time.After(timeout):
		return false
	}
}
