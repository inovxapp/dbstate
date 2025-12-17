Checklist covers the entire DBState workflow: import, diff, actions, restore, backups, and the full release path.

---

# ✅ **DBState – Release Checklist**

Run this checklist before every update/release to make sure nothing regresses.

---

## 🧪 1. Import tests (ImportDbService)

### File generation

* [ ] Basic import with 3 tables → 3 `.dbstate.php` files created
* [ ] Table without columns → warning displayed
* [ ] Tables excluded in config → properly ignored
* [ ] Import overwrites existing files when the confirmation is **yes**
* [ ] Import cancels when the confirmation is **no**

---

## 🔍 2. Diff tests (CheckDiffService)

### Tables

* [ ] Table missing in DB → detected
* [ ] Table exists in DB but not in files → detected
* [ ] No diff → message “Everything is already synchronized”

### Columns

* [ ] Missing column → detected
* [ ] Extra column → detected
* [ ] Different type → detected
* [ ] Null vs not null mismatch → detected
* [ ] Different default → detected
* [ ] Extra (auto_increment) mismatch → detected

### Edge cases

* [ ] JSON column without model cast → warning
* [ ] Invalid `.dbstate.php` file → clean error message
* [ ] Unsupported types → warning (no crash)

---

## ⚙️ 3. Action tests (RunActionsService)

### CreateTable

* [ ] CreateTable → table created
* [ ] CreateTable skipped when the table already exists
* [ ] CreateTable with invalid spec → gracefully ignored

### AddColumn

* [ ] AddColumn → column added
* [ ] AddColumn invalid spec → warning + skip

### DeleteColumn

* [ ] DeleteColumn → column removed

### RenameColumn

* [ ] RenameColumn → column renamed

### ModifyColumn

* [ ] ModifyColumn → altered via Schema Builder
* [ ] ModifyColumn failure → raw SQL fallback invoked
* [ ] ModifyColumn missing target → clean warning

### DeleteTable

* [ ] DeleteTable → table removed

### Invalid actions

* [ ] Unknown action → shown as “skipped”
* [ ] Action missing parameters → gracefully ignored

---

## 💾 4. Backup tests (BackupManager)

* [ ] Backup succeeds via mysqldump
* [ ] mysqldump missing → warning + fallback
* [ ] pg_dump missing → warning
* [ ] Invalid backup path → clean error
* [ ] User cancels (confirm no) → stop or continue according to choice
* [ ] Backup path displayed correctly

---

## ♻️ 5. Restore tests (RestoreTableService)

* [ ] Restore succeeds from SQL file → table replaced
* [ ] Restore file missing → clean error
* [ ] Unsupported driver → error displayed
* [ ] Restore process fails → clear message, no crash

---

## 🧰 6. Console UX tests (messages + colors)

* [ ] No trailing period in messages (except questions `?`)
* [ ] info/warn/error messages styled correctly
* [ ] Questions rendered using the `<question>` style
* [ ] Sections displayed (Analysis, Actions, Summary, …)
* [ ] Emojis are consistent (🟥 🟦 🟧 etc.)
* [ ] Diffs are indented properly
* [ ] Messages feel Artisan-like (clean and concise)


## 🔗 7. Integration tests (end-to-end workflow)

### Full workflow (mandatory)

* [ ] Import → `.dbstate.php` files created
* [ ] Mutate the DB manually (simulate a diff)
* [ ] CheckDiff → diff detected
* [ ] Plan → action file created
* [ ] Apply → actions executed without errors
* [ ] Re-run diff → **0 difference**

### Final result

* [ ] Entire chain works end-to-end

---

## 🚀 9. Multi-DB tests (optional but recommended)

* [ ] MySQL 8
* [ ] MariaDB
* [ ] SQLite (limited but handy for tests)

---

## 📁 10. `.dbstate.php` file tests

* [ ] Valid file → loaded correctly
* [ ] Malformed file → clean error
* [ ] Partial specifications → warnings, no crash
* [ ] Columns missing a type → “type not detected” warning
* [ ] Spatial types → warning

---

# 🎉 **Checklist completed? → Release safely 🎉**
