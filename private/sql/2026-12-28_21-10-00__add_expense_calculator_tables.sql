-- Migration: add expense calculation and transaction tables.
CREATE TABLE IF NOT EXISTS expense_calculation
(
    id       INTEGER PRIMARY KEY AUTOINCREMENT,
    owner_id INTEGER  NOT NULL,
    title    TEXT     NOT NULL,
    currency TEXT     NOT NULL DEFAULT 'EUR' CHECK (currency IN ('EUR')),
    created  DATETIME NOT NULL,
    FOREIGN KEY (owner_id) REFERENCES user (id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_expense_calculation_owner ON expense_calculation (owner_id);

CREATE TABLE IF NOT EXISTS expense_transaction
(
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    calculation_id INTEGER  NOT NULL,
    type           TEXT     NOT NULL CHECK (type IN ('expense', 'income')),
    amount_cents   INTEGER  NOT NULL CHECK (amount_cents > 0),
    interval       TEXT     NOT NULL CHECK (interval IN ('once', 'weekly', 'monthly', 'annually')),
    frequency      INTEGER  NOT NULL CHECK (frequency >= 1),
    day_of_week    INTEGER  NULL CHECK (day_of_week BETWEEN 1 AND 7),
    day_of_month   INTEGER  NULL CHECK (day_of_month BETWEEN 1 AND 31),
    month          INTEGER  NULL CHECK (month BETWEEN 1 AND 12),
    start_date     TEXT     NOT NULL,
    end_date       TEXT     NOT NULL,
    created        DATETIME NOT NULL,
    updated        DATETIME NOT NULL,
    CHECK (end_date >= start_date),
    CHECK (
        (interval = 'once' AND frequency = 1
            AND day_of_week IS NULL AND day_of_month IS NULL AND month IS NULL)
        OR (interval = 'weekly' AND day_of_week IS NOT NULL
            AND day_of_month IS NULL AND month IS NULL)
        OR (interval = 'monthly' AND day_of_month IS NOT NULL
            AND day_of_week IS NULL AND month IS NULL)
        OR (interval = 'annually' AND month IS NOT NULL
            AND day_of_month IS NOT NULL AND day_of_week IS NULL)
    ),
    FOREIGN KEY (calculation_id) REFERENCES expense_calculation (id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_expense_transaction_calculation ON expense_transaction (calculation_id);
