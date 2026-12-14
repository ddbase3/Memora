-- Run on MySQL/MariaDB in a test database. Only a session-local table is used.
-- Every result column must be PASS. The native server executes the same
-- CHAR/CAST/LOCATE expression shape emitted by SearchQueryCompilerSmoke.php.
CREATE TEMPORARY TABLE memora_search_collation_fixture (
	unicode_text VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci,
	general_text VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci
);
INSERT INTO memora_search_collation_fixture VALUES
	('EMMA', 'EMMA'),
	(CAST(CHAR(77,195,156,76,69,82) AS CHAR CHARACTER SET utf8mb4), CAST(CHAR(77,195,156,76,69,82) AS CHAR CHARACTER SET utf8mb4)),
	(CAST(CHAR(97,37,95,92,39,98) AS CHAR CHARACTER SET utf8mb4), 'aXXb');
SELECT
	IF(MIN(COLLATION(CAST(CHAR(101,109,109,97) AS CHAR CHARACTER SET utf8mb4)) = COLLATION(CAST(unicode_text AS CHAR CHARACTER SET utf8mb4))) = 1, 'PASS', 'FAIL') AS unicode_collation,
	IF(MIN(COLLATION(CAST(CHAR(101,109,109,97) AS CHAR CHARACTER SET utf8mb4)) = COLLATION(CAST(general_text AS CHAR CHARACTER SET utf8mb4))) = 1, 'PASS', 'FAIL') AS general_collation,
	IF(SUM(LOCATE(CAST(CHAR(101,109,109,97) AS CHAR CHARACTER SET utf8mb4), CAST(unicode_text AS CHAR CHARACTER SET utf8mb4)) > 0) = 1, 'PASS', 'FAIL') AS unicode_emma,
	IF(SUM(LOCATE(CAST(CHAR(101,109,109,97) AS CHAR CHARACTER SET utf8mb4), CAST(general_text AS CHAR CHARACTER SET utf8mb4)) > 0) = 1, 'PASS', 'FAIL') AS general_emma,
	IF(SUM(LOCATE(CAST(CHAR(109,195,188,108,101,114) AS CHAR CHARACTER SET utf8mb4), CAST(unicode_text AS CHAR CHARACTER SET utf8mb4)) > 0) = 1, 'PASS', 'FAIL') AS unicode_utf8,
	IF(SUM(LOCATE(CAST(CHAR(109,195,188,108,101,114) AS CHAR CHARACTER SET utf8mb4), CAST(general_text AS CHAR CHARACTER SET utf8mb4)) > 0) = 1, 'PASS', 'FAIL') AS general_utf8,
	IF(SUM(LOCATE(CAST(CHAR(37,95,92,39) AS CHAR CHARACTER SET utf8mb4), CAST(unicode_text AS CHAR CHARACTER SET utf8mb4)) > 0) = 1, 'PASS', 'FAIL') AS literal_punctuation,
	IF(SUM(LOCATE(CAST(CHAR(37,95,92,39) AS CHAR CHARACTER SET utf8mb4), CAST(general_text AS CHAR CHARACTER SET utf8mb4)) > 0) = 0, 'PASS', 'FAIL') AS no_wildcard_match
FROM memora_search_collation_fixture;
-- Exact and list predicates used by the shared type, module and structural tag filters.
SELECT
	IF(SUM(CAST(unicode_text AS CHAR CHARACTER SET utf8mb4) = CAST(CHAR(101,109,109,97) AS CHAR CHARACTER SET utf8mb4)) = 1, 'PASS', 'FAIL') AS unicode_identifier,
	IF(SUM(CAST(general_text AS CHAR CHARACTER SET utf8mb4) = CAST(CHAR(101,109,109,97) AS CHAR CHARACTER SET utf8mb4)) = 1, 'PASS', 'FAIL') AS general_identifier,
	IF(SUM(CAST(unicode_text AS CHAR CHARACTER SET utf8mb4) IN (CAST(CHAR(101,109,109,97) AS CHAR CHARACTER SET utf8mb4), CAST(CHAR(109,195,188,108,101,114) AS CHAR CHARACTER SET utf8mb4))) = 2, 'PASS', 'FAIL') AS unicode_identifier_list,
	IF(SUM(CAST(general_text AS CHAR CHARACTER SET utf8mb4) IN (CAST(CHAR(101,109,109,97) AS CHAR CHARACTER SET utf8mb4), CAST(CHAR(109,195,188,108,101,114) AS CHAR CHARACTER SET utf8mb4))) = 2, 'PASS', 'FAIL') AS general_identifier_list
FROM memora_search_collation_fixture;
DROP TEMPORARY TABLE memora_search_collation_fixture;
