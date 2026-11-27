PRAGMA foreign_keys=ON;
CREATE TABLE IF NOT EXISTS users (
 id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT UNIQUE, pw TEXT,
 role TEXT NOT NULL CHECK(role IN ('patient','staff','admin')), name TEXT NOT NULL,
 barangay TEXT, contact TEXT, failed INTEGER DEFAULT 0, locked_until REAL DEFAULT 0,
 active INTEGER DEFAULT 1, patient_no TEXT UNIQUE, sex TEXT, birthdate TEXT, address TEXT,
 head_id INTEGER, relationship TEXT, philhealth_no TEXT, nickname TEXT
);
CREATE TABLE IF NOT EXISTS rhu_units(id INTEGER PRIMARY KEY AUTOINCREMENT,name TEXT UNIQUE NOT NULL);
CREATE TABLE IF NOT EXISTS doctors(id INTEGER PRIMARY KEY AUTOINCREMENT,name TEXT,specialty TEXT,rhu_id INTEGER);
CREATE TABLE IF NOT EXISTS schedules(id INTEGER PRIMARY KEY AUTOINCREMENT,doctor_id INTEGER,date TEXT,shift TEXT,status TEXT,rhu_id INTEGER,UNIQUE(doctor_id,date));
CREATE TABLE IF NOT EXISTS checkups(id INTEGER PRIMARY KEY AUTOINCREMENT,patient_id INTEGER,date TEXT,doctor TEXT,notes TEXT,followup TEXT);
CREATE TABLE IF NOT EXISTS yakap(patient_id INTEGER PRIMARY KEY,rhu_id INTEGER,registered_by INTEGER,date TEXT,verified_note TEXT);
CREATE TABLE IF NOT EXISTS kb(id INTEGER PRIMARY KEY AUTOINCREMENT,title TEXT,body TEXT);
CREATE TABLE IF NOT EXISTS audit(id INTEGER PRIMARY KEY AUTOINCREMENT,who INTEGER,action TEXT,detail TEXT,at TEXT DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE IF NOT EXISTS account_recovery_events(token_digest TEXT PRIMARY KEY,account_id INTEGER NOT NULL,completed_at TEXT DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE IF NOT EXISTS rate_limit(client TEXT NOT NULL,ts REAL NOT NULL);
CREATE INDEX IF NOT EXISTS idx_rate_limit_client ON rate_limit(client,ts);
CREATE INDEX IF NOT EXISTS idx_checkups_patient ON checkups(patient_id,date);
CREATE INDEX IF NOT EXISTS idx_users_role ON users(role);
CREATE INDEX IF NOT EXISTS idx_schedules_date ON schedules(date);
