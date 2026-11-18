import pino from 'pino';

const REDACTED = '[Redacted]';
const MAX_DEPTH = 8;
const MAX_ARRAY_ITEMS = 50;
const MAX_TEXT_LENGTH = 1_000;
const SAFE_CONSOLE_MARKER = Symbol.for('grupizo.safe-console-installed');

const sensitiveKeys = new Set([
  'account',
  'advsecretkey',
  'auth',
  'authentication',
  'authstate',
  'buffer',
  'creds',
  'credentials',
  'key',
  'keys',
  'me',
  'noisekey',
  'privatekey',
  'privatekeys',
  'registrationid',
  'session',
  'sessionentry',
  'sessions',
  'signal',
  'signedidentitykey',
  'signedprekey',
]);

const normalizeKey = (key) => String(key).replace(/[^a-z0-9]/gi, '').toLowerCase();

export const isSensitiveLogKey = (key) => {
  const normalized = normalizeKey(key);
  if (sensitiveKeys.has(normalized)) return true;
  return normalized.endsWith('privatekey')
    || normalized.endsWith('secretkey')
    || normalized.endsWith('authtoken')
    || normalized.endsWith('accesstoken')
    || normalized.endsWith('refreshtoken');
};

export const sanitizeLogText = (value) => {
  let text = String(value)
    .replace(/-----BEGIN [^-]*PRIVATE KEY-----[\s\S]*?-----END [^-]*PRIVATE KEY-----/gi, REDACTED)
    .replace(/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/-]+=*/gi, `$1 ${REDACTED}`)
    .replace(/([a-z][a-z0-9+.-]*:\/\/[^\s:/?#]+:)[^\s@/]+@/gi, `$1${REDACTED}@`)
    .replace(/\b[A-Fa-f0-9]{64,}\b/g, REDACTED)
    .replace(/\b[A-Za-z0-9+/=_-]{96,}\b/g, REDACTED)
    .replace(/[\r\n\t]+/g, ' ')
    .trim();

  if (text.length > MAX_TEXT_LENGTH) text = `${text.slice(0, MAX_TEXT_LENGTH)}…`;
  return text;
};

const sanitizeError = (error, seen, depth) => {
  const result = {
    type: sanitizeLogText(error.name || 'Error'),
    message: sanitizeLogText(error.message || 'Unexpected error.'),
  };
  for (const key of ['code', 'statusCode', 'errno', 'syscall']) {
    if (error[key] !== undefined) result[key] = sanitizeLogPayload(error[key], seen, depth + 1);
  }
  return result;
};

export const sanitizeLogPayload = (value, seen = new WeakSet(), depth = 0) => {
  if (value === null || value === undefined || typeof value === 'boolean' || typeof value === 'number') return value;
  if (typeof value === 'bigint') return value.toString();
  if (typeof value === 'string') return sanitizeLogText(value);
  if (typeof value === 'function' || typeof value === 'symbol') return `[${typeof value}]`;
  if (Buffer.isBuffer(value) || value instanceof Uint8Array) {
    return { buffer_present: true, buffer_length: value.byteLength };
  }
  if (value instanceof Error) return sanitizeError(value, seen, depth);
  if (value instanceof Date) return value.toISOString();
  if (depth >= MAX_DEPTH) return '[Maximum log depth reached]';
  if (typeof value !== 'object') return sanitizeLogText(value);
  if (seen.has(value)) return '[Circular]';
  seen.add(value);

  if (Array.isArray(value)) {
    return value.slice(0, MAX_ARRAY_ITEMS).map((item) => sanitizeLogPayload(item, seen, depth + 1));
  }

  const result = {};
  for (const [key, entry] of Object.entries(value)) {
    result[key] = isSensitiveLogKey(key) ? REDACTED : sanitizeLogPayload(entry, seen, depth + 1);
  }
  return result;
};

export const sanitizeLogArguments = (argumentsList) => argumentsList.map((argument) => sanitizeLogPayload(argument));

export const installSafeConsole = (target = console) => {
  if (target?.[SAFE_CONSOLE_MARKER] === true) return target;
  for (const methodName of ['debug', 'dir', 'error', 'info', 'log', 'trace', 'warn']) {
    const original = typeof target?.[methodName] === 'function' ? target[methodName].bind(target) : null;
    if (!original) continue;
    target[methodName] = (...args) => original(...sanitizeLogArguments(args));
  }
  Object.defineProperty(target, SAFE_CONSOLE_MARKER, { value: true, configurable: false });
  return target;
};

const redactionPaths = [
  'account', 'advSecretKey', 'auth', 'authentication', 'authState', 'buffer', 'creds', 'credentials',
  'key', 'keys', 'me', 'noiseKey', 'privateKey', 'privateKeys', 'registrationId', 'session', 'sessionEntry',
  'sessions', 'signal', 'signedIdentityKey', 'signedPreKey',
  '*.account', '*.auth', '*.authState', '*.creds', '*.credentials', '*.key', '*.keys', '*.privateKey',
  '*.session', '*.sessionEntry', '*.sessions', '*.signal',
];

export const createSafeLogger = ({ level = 'warn', destination } = {}) => pino({
  level,
  redact: { paths: redactionPaths, censor: REDACTED },
  hooks: {
    logMethod(inputArgs, method) {
      return method.apply(this, sanitizeLogArguments(inputArgs));
    },
  },
}, destination);
