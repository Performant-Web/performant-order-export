# Roadmap

**Now: v0.1** (the free scope in SPEC §6, and every **v0.1** row of the parity table in SPEC §4). The planner fills this repo's queue with `ready` issues from SPEC.md; the developer takes the highest-priority, then oldest, pickable one (factory DECISIONS rows 90, 94 and 108).

**Build order:** the column registry (`Columns`), the query (`Query`) and the CSV writer with its formula guard (`CsvWriter`) first; they don't depend on each other and everything else uses them; then rows and layout (F3), profiles (F4) and the batched job with its protected files (`ExportJob`, `Files`, `Download`); then the screen (F1, F2), past exports (F6), WP-CLI (F7) and filters and support (F8).

**Next:** feedback from the first users, then the **later** rows of the parity table, then the Pro candidates in SPEC §6 (in the Pro repo, once v0.1 ships).
