# Experimental (not loading)

Every file here fails `php -l`: parse errors, duplicate method declarations, or constant expressions PHP rejects. They were moved here from `src/php/` on 2026-12-07 so that the live code is clean and CI passes.

Nothing in `src/php/` loads these files. The autoloader maps only `Core\`, `Modules\` and `Api\` to `src/php/core`, `src/php/modules` and `src/php/api`, so these classes cannot be autoloaded from here.

Some live files refer to these classes by name (for example `BlockchainManager` uses `TokenManager`, and `ApiVersionManager` and `ComplianceMonitoringManager` use `RegulatoryReportingManager`). Those paths already fail with a fatal error, so this move does not change behaviour.

To bring a file back:

1. Fix it so that `php -l` passes and the duplicate or constant problem is resolved.
2. Move it back to the same subpath under `src/php/`.
3. Run `php -l` on it and the PHPUnit suite.

The per-file decision (repair or delete) is tracked in `todo.md` under "Files that do not load".
