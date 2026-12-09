ALTER TABLE customers ADD COLUMN email VARCHAR(255);

ALTER TABLE customers ADD COLUMN address TEXT;

CREATE UNIQUE INDEX IF NOT EXISTS idx_customers_email
ON customers(email)
WHERE email IS NOT NULL AND email <> '';
