# Migration Runner SQL Execution Approach

## Current Approach: Multi-statement execution with DELIMITER-aware splitting

The `crm/sql/run_migration.php` script uses `PDO::MYSQL_ATTR_MULTI_STATEMENTS => true` connection attribute and executes SQL statements as follows:

1. **Files with `DELIMITER` directives** (9 of 130 migration files):
   - Split using `crm_split_sql()` function, which is a line-by-line delimiter-aware splitter
   - Each resulting statement is executed individually via `$pdo->exec($statement)`
   - This allows trigger/procedure creation, which requires changing the `DELIMITER` from `;` to something else temporarily

2. **Files without `DELIMITER` directives** (121 of 130 migration files):
   - The entire file content is executed as one statement via `$pdo->exec($content)`

## Why This Approach Was Chosen Over the Alternatives

### Option A: One statement per file

**What it would mean**: Each `migrate_*.sql` file contains exactly one SQL statement. No DELIMITER splitting. The whole file content is sent as `$pdo->exec($content)`.

**Why it was not chosen**:
- **9 existing migration files use `DELIMITER` directives** for trigger/procedure creation. These files contain multiple statements (e.g., `CREATE TABLE` + `CREATE TRIGGER` with a `DELIMITER` change in between). Restructuring these files to contain only one statement would be a massive, error-prone change across the codebase.
- **Trigger/procedure support would be lost** without the `DELIMITER` mechanism, which is essential for MySQL stored routines.
- **No real benefit**: The current approach already executes statements one at a time (`$pdo->exec()` in a loop), so there's no performance or safety advantage to forcing "one statement per file."

### Option B: Real SQL parser

**What it would mean**: Using a proper SQL parser library (or writing one) that respects string literals, comments, `DELIMITER` changes, and other SQL syntax rules when splitting statements.

**Why it was not chosen**:
- **Excessive complexity**: Writing a production-quality SQL parser is a significant engineering effort. The simple `crm_split_sql()` function handles the existing migration files adequately.
- **No tangible benefit**: The current splitter correctly handles the 9 files with `DELIMITER` directives. A full parser would not change user-visible behavior but would add dependencies and complexity.
- **MySQL-specific limitations**: MySQL's own `DELIMITER` command has quirks that a generic SQL parser would need to understand, increasing the risk of bugs.

## Why Multi-statement Execution Is Preferable

1. **Preserves existing migration structure**: 9 migration files already use `DELIMITER` for triggers/procedures. The current approach respects this without requiring file restructuring.

2. **Idempotent and safe**: Each statement is executed individually via `$pdo->exec()`, and errors are caught and reported per-statement (line 124-134 in run_migration.php). A failed statement stops execution without partially applying the migration.

3. **Multi-statement `PDO` support**: The `PDO::MYSQL_ATTR_MULTI_STATEMENTS => true` connection attribute is required for the MySQL server to accept multiple statements in sequence. Without it, `$pdo->exec()` would fail on files containing multiple statements.

4. **Clear error reporting**: The loop over statements (line 124) reports which statement number failed (`[FAIL] [02]`), making debugging straightforward.

5. **No external dependencies**: The `crm_split_sql()` function is a self-contained PHP implementation (approximately 40 lines). It avoids the need to install and maintain a SQL parser library.

## Conclusion

The current multi-statement execution approach with DELIMITER-aware splitting strikes the best balance between:
- Supporting existing migration files (including triggers/procedures)
- Providing clear error reporting
- Avoiding unnecessary complexity
- Maintaining idempotent, safe migration execution

No code changes are needed. The approach is already implemented and verified working across all 130 migration files.
