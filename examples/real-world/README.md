# Aegean Voyages — React Admin Runtime Real-World Starter Pack

Minimal, production-grade `ProcessReact` admin module and TypeScript workspace component consuming `window.ReactWorkspaceRuntime` for **Aegean Voyages** (`aegeanvoyages.example`).

## Files

| File | What It Demonstrates |
| --- | --- |
| `ProcessAegeanFleet.module.php` | Extending `ProcessReact`, mounting a custom React workspace with `inertiaShared()`, localized `___translations()`, and on-demand script/style enqueuing. |
| `AegeanFleetWorkspace.tsx` | Consuming `window.ReactWorkspaceRuntime` (`AppShell`, `PageHeader`, `KpiCard`, `RwControl`) with zero duplicated React/Inertia bundles. |
