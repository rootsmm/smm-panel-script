-- Money is stored in millionths of a dollar, as whole numbers. The CHECK is what makes a negative balance impossible.
CREATE TABLE IF NOT EXISTS users (
  id INTEGER PRIMARY KEY, email TEXT NOT NULL UNIQUE COLLATE NOCASE, password TEXT NOT NULL, key_hash TEXT UNIQUE,
  balance INTEGER NOT NULL DEFAULT 0 CHECK (balance >= 0), created_at INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS ledger (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL REFERENCES users(id), delta INTEGER NOT NULL, note TEXT NOT NULL, created_at INTEGER NOT NULL);
CREATE INDEX IF NOT EXISTS ledger_user ON ledger(user_id, id);
CREATE TABLE IF NOT EXISTS services ( -- id is the provider's own service ID
  id INTEGER PRIMARY KEY, name TEXT NOT NULL, category TEXT NOT NULL, cost INTEGER NOT NULL, min INTEGER NOT NULL, max INTEGER NOT NULL,
  refill INTEGER NOT NULL, cancel INTEGER NOT NULL, active INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS orders (
  id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL REFERENCES users(id), service_id INTEGER NOT NULL REFERENCES services(id),
  link TEXT NOT NULL, quantity INTEGER NOT NULL, charge INTEGER NOT NULL, refunded INTEGER NOT NULL DEFAULT 0, provider_order TEXT,
  status TEXT NOT NULL DEFAULT 'New', start_count INTEGER, remains INTEGER, note TEXT NOT NULL DEFAULT '', created_at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS orders_user ON orders(user_id, id);
CREATE INDEX IF NOT EXISTS orders_status ON orders(status);
CREATE TABLE IF NOT EXISTS attempts (who TEXT NOT NULL, at INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS meta (k TEXT PRIMARY KEY, v TEXT NOT NULL);
