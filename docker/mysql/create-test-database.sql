-- The tests drop their tables on every run, so they never share a database with the site.
CREATE DATABASE IF NOT EXISTS awardflow_tests CHARACTER SET utf8mb4;
