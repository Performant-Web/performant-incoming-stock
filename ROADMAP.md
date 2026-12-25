# Roadmap

**Now: v0.1** (the free scope in SPEC §7, and every **v0.1** row of the parity table in SPEC §4). The planner fills this repo's queue with `ready` issues from SPEC.md; the developer takes the highest-priority, then oldest, pickable one (factory DECISIONS rows 90, 94 and 108).

**Build order:** Milestone 1: `Lifecycle`, `Shipments`, `Lines`, `DateRules` with PHPUnit (the tables, and which date shows). Milestone 2: `Admin\Screen`, `Admin\ShipmentForm` (F1). Milestone 3: `Receiver` with the guarded receive update and its double-click tests (F3, F5). Milestone 4: `Display\ExpectedLine`, `CachePurge` (F2). Milestone 5: `Jobs\RolloverJob` (F4). Milestone 6: `Status`, `Cli`, Site Health, Copy diagnostics, the multisite and uninstall suites (F6, §14).

**Next:** feedback from the first users, then the **later** rows of the parity table, then the Pro candidates in SPEC §7 (in the Pro repo, once v0.1 ships).
