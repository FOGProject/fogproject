# Named schema steps, one file per step

`commons/schema-named.php` is frozen (#3193). A new schema step is a file in
this directory named `<id>.php`, which returns one step array. The file name
must be the step's ID. See ADR 0064 and the repo `CLAUDE.md` section
"Schema steps are named".
