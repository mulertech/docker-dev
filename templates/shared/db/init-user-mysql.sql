CREATE USER IF NOT EXISTS 'user'@'%' IDENTIFIED BY 'password';
GRANT ALL PRIVILEGES ON db.* TO 'user'@'%';

-- The test environment suffixes the database name with _test (doctrine.yaml, when@test).
CREATE DATABASE IF NOT EXISTS db_test;
GRANT ALL PRIVILEGES ON db_test.* TO 'user'@'%';

FLUSH PRIVILEGES;
