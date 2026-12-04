-- LMIA tables in grantconts (govdata-serving). Loaded by database/lmia (run.sh). Source: ESDC Positive and Negative
-- LMIA Employers Lists, open.canada.ca, Open Government Licence - Canada.

CREATE TABLE IF NOT EXISTS lmia_files (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  outcome       ENUM('positive','negative') NOT NULL,
  period        VARCHAR(10) NOT NULL COMMENT '2018Q4, or 2015 for annual files',
  year          SMALLINT UNSIGNED NOT NULL,
  quarter       TINYINT UNSIGNED NOT NULL COMMENT '0 = annual file (2014-2016)',
  resource_id   CHAR(36) NOT NULL,
  url           VARCHAR(400) NOT NULL,
  last_modified DATETIME NULL,
  sha256        CHAR(64) NOT NULL,
  title         VARCHAR(400) NULL,
  span_quarters TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '1 = a quarter, 2 = 2017 H1 file, 4 = annual file',
  status        ENUM('loaded','duplicate') NOT NULL DEFAULT 'loaded' COMMENT 'duplicate = byte-identical to another period: rows not loaded',
  note          VARCHAR(400) NULL,
  rows_loaded   INT UNSIGNED NOT NULL DEFAULT 0,
  loaded_at     DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_resource (resource_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS lmia_rows (
  id                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
  file_id            INT UNSIGNED NOT NULL,
  row_no             INT UNSIGNED NOT NULL COMMENT 'row number in the source file (1-based), for provenance',
  outcome            ENUM('positive','negative') NOT NULL,
  year               SMALLINT UNSIGNED NOT NULL,
  quarter            TINYINT UNSIGNED NOT NULL COMMENT '0 = annual file (2014-2016); 1 with span_quarters 2 = 2017 January-June',
  span_quarters      TINYINT UNSIGNED NOT NULL DEFAULT 1,
  province           CHAR(2) NOT NULL,
  stream             VARCHAR(40) NULL COMMENT 'High Wage, Low Wage, Global Talent, Primary Agriculture, Permanent Resident only... NULL before 2017',
  employer_raw       VARCHAR(400) NOT NULL,
  address_raw        VARCHAR(400) NULL,
  city               VARCHAR(120) NULL,
  postal_code        CHAR(6) NULL COMMENT 'no space, upper case, when the address has one',
  noc_version        SMALLINT NULL COMMENT '2011 or 2021',
  noc_code           VARCHAR(5) NULL,
  noc_title          VARCHAR(300) NULL,
  incorporate_status VARCHAR(60) NULL COMMENT 'from 2024 files',
  lmias              INT UNSIGNED NULL COMMENT 'approved (or refused) LMIAs; NULL in files that do not give it',
  positions          INT UNSIGNED NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_source (file_id, row_no),
  KEY idx_period (year, quarter, outcome),
  KEY idx_postal (postal_code),
  KEY idx_noc (noc_version, noc_code),
  FULLTEXT KEY ft_employer (employer_raw)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
