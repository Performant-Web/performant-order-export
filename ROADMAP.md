# Roadmap

**Now: v0.1, then v0.2.** v0.1 (the free scope in SPEC §6, and every **v0.1** row of the parity table in SPEC §4). The planner fills this repo's queue with `ready` issues from SPEC.md; the developer takes the highest-priority, then oldest, pickable one (factory DECISIONS rows 90, 94 and 108).

**Build order:** the column registry (`Columns`), the query (`Query`) and the CSV writer with its formula guard (`CsvWriter`) first; they don't depend on each other and everything else uses them; then rows and layout (F3), profiles (F4) and the batched job with its protected files (`ExportJob`, `Files`, `Download`); then the screen (F1, F2), past exports (F6), WP-CLI (F7) and filters and support (F8).

**v0.2** (SPEC §6 F9–F10, §12; v0.2 issues do not wait for a release: Mike, 12-25). **Build order, after the v0.1 milestones:** the two filters first (F9: `Query`, then `Admin\FilterRows`, then the CLI check), then `Summary` and its layout (F10), which builds on the job and `BatchWriter` from v0.1. Excel is v0.3 (SPEC §11 Decision 10: OpenSpout, PHP version for Mike to choose); summary by customer waits on Mike (Decision 11).

**Next:** feedback from the first users, then what remains of the **later** list (Excel, v0.3), then the Pro candidates in SPEC §6 (in the Pro repo, once v0.1 ships).
