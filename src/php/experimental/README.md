# Experimental (not loading)

Every file here fails `php -l`: parse errors, duplicate method declarations, or constant expressions PHP rejects. They were moved here from `src/php/` on 2026-12-07 so that the live code is clean and CI passes.

Nothing in `src/php/` loads these files. The autoloader maps only `Core\`, `Modules\` and `Api\` to `src/php/core`, `src/php/modules` and `src/php/api`, so these classes cannot be autoloaded from here.

Some live files refer to these classes by name (for example `BlockchainManager` uses `TokenManager`, and `ApiVersionManager` and `ComplianceMonitoringManager` use `RegulatoryReportingManager`). Those paths already fail with a fatal error, so this move does not change behaviour.

To bring a file back:

1. Fix it so that `php -l` passes and the duplicate or constant problem is resolved.
2. Move it back to the same subpath under `src/php/`.
3. Run `php -l` on it and the PHPUnit suite.

The per-file decision (repair or delete) is tracked in `todo.md` under "Files that do not load".

## Duplicates moved here (2026-12-07)

These files parse, but nothing calls them. Each has a live copy, or nothing needs the feature yet. Callers were checked by searching `src/`, `public/`, `bin/`, `tests/`, `config/` and `scripts/` for the class name, and for the path string where one is used.

- `core/Accessibility/AccessibilityManagerRefactored.php`: kept `core/AccessibilityManager.php`
- `modules/LaborEmployment/LaborModuleRefactored.php`: kept `LaborModule.php`
- `modules/ServiceModuleOptimized.php`: kept `ServiceModule.php`
- `core/DatabaseOptimizer.php`, `core/DatabaseQueryOptimizer.php`: no callers
- `core/DatabaseOptimized.php`: kept `core/Database.php`. The `database.optimized` container binding was removed because nothing requested it.
- `core/Analytics/KPIManager.php`, `core/Analytics/UserBehaviorTracker.php`, `core/Analytics/PredictiveAnalyticsEngine.php`: kept `core/Services/` versions, which `AdvancedAnalytics` uses
- `core/MLPredictiveAnalyticsManager.php`: no callers
- `core/AdvancedCacheManager.php`, `core/ModuleCacheManager.php`, `core/Cache/MultiLayerCache.php`: no callers. `CacheManager.php` is the live cache.

Still in `src/php/` on purpose: `Router.php` (base class of `RouterOptimized`, which is live), `CacheManager.php`, `ServiceModule.php`, `Services/MLProcessor.php` (used by `PredictiveAnalyticsService`).

## Global-namespace service modules (2026-12-07)

Twenty-four modules in `experimental/modules/` have no `namespace` line and extend a bare `ServiceModule`. They fatal on load. Their load-time fixes are applied: `extends \Modules\ServiceModule`, protected members, `bool` and `void` return types, and `SmallBusinessDevelopmentModule::exportDataset` (renamed from `exportData`, which conflicted with the base contract). Before they can go back under `src/php/modules/`, each one still needs `getMetadata()`, `getDefaultConfig()` and `initializeModule()`. Its `require_once __DIR__ . '/../ServiceModule.php'` also assumes the live folder layout and must be fixed on the move back.
