export type Level = "fatal" | "error" | "warning" | "info" | "debug";

export type InitOptions = {
  dsn?: string;
  environment?: string;
  release?: string;
  serverName?: string;
  tags?: Record<string, string | number | boolean>;
  timeout?: number;
  captureUncaught?: boolean;
};

export type User = { id?: string; email?: string; username?: string; ip_address?: string; [key: string]: unknown };

export type CaptureContext = {
  level?: Level;
  tags?: Record<string, string | number | boolean | null | undefined>;
  extra?: Record<string, unknown>;
  user?: User;
  fingerprint?: string[];
  mechanism?: { type: string; handled: boolean };
};

export function init(options?: InitOptions): void;
export function captureException(error: unknown, context?: CaptureContext): string | undefined;
export function captureMessage(message: string, context?: Level | CaptureContext): string | undefined;
export function flush(timeout?: number): Promise<boolean>;
