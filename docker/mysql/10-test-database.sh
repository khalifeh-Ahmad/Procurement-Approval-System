#!/bin/bash
# Run by the MySQL image once, when its data volume is empty: the isolated test database and an account that
# reaches nothing else, as TestDatabaseGuard requires (backend/README.md, Testing).
set -e

MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql --protocol=socket -uroot <<SQL
CREATE DATABASE procurement_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'procurement_test'@'%' IDENTIFIED BY '$DB_TEST_PASSWORD';
-- \_ makes the underscore literal (unescaped, _ is a wildcard in grants).
GRANT ALL PRIVILEGES ON \`procurement\\_test\`.* TO 'procurement_test'@'%';
SQL
