<?php

namespace Bugsink;

const SDK_NAME = 'bugsink-lite-client.php';
const SDK_VERSION = '0.1.0';
const MAX_EVENTS_PER_MINUTE = 30;
const MAX_CAUSES = 5;
const MAX_FRAMES = 60;
const CONTEXT_LINES = 5;

final class State
{
    public static ?array $options = null;
    public static ?array $target = null;
    public static int $sent = 0;
    public static int $minute = 0;
    public static bool $handlersInstalled = false;
    public static array $sources = [];
    public static bool $uncaughtCaptured = false;
}

function init(array $options = []): void
{
    $options += [
        'dsn' => getenv('SENTRY_DSN') ?: null,
        'environment' => getenv('SENTRY_ENVIRONMENT') ?: 'production',
        'release' => getenv('SENTRY_RELEASE') ?: null,
        'server_name' => gethostname() ?: null,
        'tags' => [],
        'timeout' => 3,
        'error_types' => E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED,
        'capture_uncaught' => true,
    ];
    State::$options = $options;
    State::$target = null;
    if (!$options['dsn']) {
        return;
    }
    $parts = parse_url($options['dsn']);
    $segments = array_values(array_filter(explode('/', $parts['path'] ?? '')));
    $projectId = array_pop($segments);
    if (empty($parts['user']) || !$projectId || empty($parts['host'])) {
        error_log('[bugsink] invalid DSN');
        return;
    }
    $base = $segments ? '/' . implode('/', $segments) : '';
    $port = isset($parts['port']) ? ':' . $parts['port'] : '';
    State::$target = [
        'dsn' => $options['dsn'],
        'key' => $parts['user'],
        'endpoint' => "{$parts['scheme']}://{$parts['host']}{$port}{$base}/api/{$projectId}/envelope/",
    ];
    if ($options['capture_uncaught'] && !State::$handlersInstalled) {
        State::$handlersInstalled = true;
        installHandlers();
    }
}

function installHandlers(): void
{
    $previousException = set_exception_handler(null);
    set_exception_handler(function (\Throwable $error) use ($previousException) {
        captureException($error, ['level' => 'fatal', 'mechanism' => ['type' => 'exception_handler', 'handled' => false]]);
        State::$uncaughtCaptured = true;
        if ($previousException) {
            $previousException($error);
            return;
        }
        throw $error;
    });
    $previousError = set_error_handler(null);
    set_error_handler(function (int $severity, string $message, string $file = '', int $line = 0) use ($previousError) {
        if ((error_reporting() & $severity) && (State::$options['error_types'] & $severity)) {
            $error = new \ErrorException($message, 0, $severity, $file, $line);
            captureException($error, ['level' => severityLevel($severity), 'mechanism' => ['type' => 'error_handler', 'handled' => false], 'skip_frames' => 1]);
        }
        return $previousError ? (bool) $previousError($severity, $message, $file, $line) : false;
    });
    register_shutdown_function(function () {
        $error = error_get_last();
        if (!$error || !($error['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR))) {
            return;
        }
        if (State::$uncaughtCaptured && str_starts_with($error['message'], 'Uncaught ')) {
            return;
        }
        $exception = new \ErrorException($error['message'], 0, $error['type'], $error['file'], $error['line']);
        captureException($exception, ['level' => 'fatal', 'mechanism' => ['type' => 'shutdown', 'handled' => false]]);
    });
}

function severityLevel(int $severity): string
{
    return match (true) {
        (bool) ($severity & (E_DEPRECATED | E_USER_DEPRECATED | E_NOTICE | E_USER_NOTICE | 2048)) => 'info',
        (bool) ($severity & (E_WARNING | E_USER_WARNING | E_CORE_WARNING | E_COMPILE_WARNING)) => 'warning',
        default => 'error',
    };
}

function clip(string $value, int $limit = 8192): string
{
    return strlen($value) > $limit ? substr($value, 0, $limit) . '…' : $value;
}

function sourceLines(string $file): ?array
{
    if (array_key_exists($file, State::$sources)) {
        return State::$sources[$file];
    }
    $lines = null;
    if (is_file($file) && filesize($file) <= 512 * 1024) {
        $content = @file_get_contents($file);
        $lines = $content === false ? null : explode("\n", $content);
    }
    if (count(State::$sources) >= 30) {
        array_shift(State::$sources);
    }
    return State::$sources[$file] = $lines;
}

function frame(string $file, int $line, string $function): array
{
    $frame = [
        'filename' => $file,
        'abs_path' => $file,
        'lineno' => $line,
        'function' => $function,
        'in_app' => !str_contains($file, '/vendor/'),
    ];
    $lines = $frame['in_app'] ? sourceLines($file) : null;
    $index = $line - 1;
    if ($lines && $index >= 0 && $index < count($lines)) {
        $cut = fn ($text) => substr(rtrim($text, "\r"), 0, 300);
        $frame['context_line'] = $cut($lines[$index]);
        $frame['pre_context'] = array_map($cut, array_slice($lines, max(0, $index - CONTEXT_LINES), min($index, CONTEXT_LINES)));
        $frame['post_context'] = array_map($cut, array_slice($lines, $index + 1, CONTEXT_LINES));
    }
    return $frame;
}

function stacktrace(\Throwable $error, int $skip = 0): ?array
{
    $frames = [];
    $file = $error->getFile();
    $line = $error->getLine();
    foreach (array_slice($error->getTrace(), $skip) as $item) {
        $function = isset($item['class']) ? $item['class'] . ($item['type'] ?? '::') . $item['function'] : ($item['function'] ?? '?');
        $frames[] = frame($file, $line, $function);
        $file = $item['file'] ?? '[internal]';
        $line = $item['line'] ?? 0;
        if (count($frames) >= MAX_FRAMES) {
            break;
        }
    }
    $frames[] = frame($file, $line, '{main}');
    return ['frames' => array_reverse($frames)];
}

function exceptionValues(\Throwable $error, array $mechanism, int $skip): array
{
    $values = [];
    for ($cursor = $error; $cursor && count($values) < MAX_CAUSES; $cursor = $cursor->getPrevious()) {
        array_unshift($values, [
            'type' => get_class($cursor),
            'value' => clip($cursor->getMessage()),
            'stacktrace' => stacktrace($cursor, $cursor === $error ? $skip : 0),
            'mechanism' => $cursor === $error ? $mechanism : ['type' => 'chained', 'handled' => true],
        ]);
    }
    return $values;
}

function buildEvent(string $level, array $fields, array $context): array
{
    $options = State::$options;
    $tags = [];
    foreach (array_merge($options['tags'], $context['tags'] ?? []) as $key => $value) {
        if ($value !== null) {
            $tags[$key] = substr((string) $value, 0, 200);
        }
    }
    $event = [
        'event_id' => bin2hex(random_bytes(16)),
        'timestamp' => microtime(true),
        'platform' => 'php',
        'level' => $context['level'] ?? $level,
        'environment' => $options['environment'],
        'release' => $options['release'],
        'server_name' => $options['server_name'],
        'tags' => (object) $tags,
        'contexts' => [
            'runtime' => ['name' => 'php', 'version' => PHP_VERSION],
            'os' => ['name' => PHP_OS_FAMILY],
        ],
        'sdk' => ['name' => SDK_NAME, 'version' => SDK_VERSION],
    ];
    if (!empty($context['extra'])) {
        $event['extra'] = $context['extra'];
    }
    if (!empty($context['user']) && array_filter($context['user'])) {
        $event['user'] = $context['user'];
    }
    if (!empty($context['fingerprint'])) {
        $event['fingerprint'] = $context['fingerprint'];
    }
    if (PHP_SAPI !== 'cli' && isset($_SERVER['REQUEST_URI'])) {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' ? 'https' : 'http';
        $event['request'] = [
            'method' => $_SERVER['REQUEST_METHOD'] ?? 'GET',
            'url' => $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . strtok($_SERVER['REQUEST_URI'], '?'),
        ];
        $email = $_SERVER['HTTP_CF_ACCESS_AUTHENTICATED_USER_EMAIL'] ?? null;
        if ($email && empty($event['user'])) {
            $event['user'] = ['email' => $email];
        }
    }
    return array_merge($event, $fields);
}

function send(array $event): void
{
    $target = State::$target;
    $minute = intdiv(time(), 60);
    if (State::$minute !== $minute) {
        State::$minute = $minute;
        State::$sent = 0;
    }
    if (!$target || State::$sent >= MAX_EVENTS_PER_MINUTE) {
        return;
    }
    State::$sent++;
    $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR;
    $body = implode("\n", [
        json_encode(['event_id' => $event['event_id'], 'dsn' => $target['dsn'], 'sent_at' => gmdate('Y-m-d\TH:i:s\Z'), 'sdk' => $event['sdk']], $flags),
        '{"type":"event"}',
        json_encode($event, $flags, 32),
    ]);
    $context = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => implode("\r\n", [
            'Content-Type: application/x-sentry-envelope',
            'X-Sentry-Auth: Sentry sentry_version=7, sentry_key=' . $target['key'] . ', sentry_client=' . SDK_NAME . '/' . SDK_VERSION,
        ]),
        'content' => $body,
        'timeout' => State::$options['timeout'],
        'ignore_errors' => true,
    ]]);
    $response = @file_get_contents($target['endpoint'], false, $context, 0, 4096);
    $status = isset($http_response_header[0]) && preg_match('/\s(\d{3})\s?/', $http_response_header[0], $match) ? (int) $match[1] : 0;
    if ($response === false || $status >= 300 || $status === 0) {
        error_log('[bugsink] send failed ' . $status . ' ' . substr((string) $response, 0, 200));
    }
}

function captureException(\Throwable $error, array $context = []): ?string
{
    if (!State::$target) {
        return null;
    }
    $mechanism = $context['mechanism'] ?? ['type' => 'generic', 'handled' => true];
    $event = buildEvent('error', ['exception' => ['values' => exceptionValues($error, $mechanism, $context['skip_frames'] ?? 0)]], $context);
    send($event);
    return $event['event_id'];
}

function captureMessage(string $message, string|array $context = []): ?string
{
    if (!State::$target) {
        return null;
    }
    $context = is_string($context) ? ['level' => $context] : $context;
    $event = buildEvent('info', ['message' => ['formatted' => clip($message)]], $context);
    send($event);
    return $event['event_id'];
}
