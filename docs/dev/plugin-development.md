Written for: developers who want to extend the platform.

# Plugin development

**Status: the plugin API exists, but the application does not load plugins yet.** Nothing in the
running application creates `PluginManager`, so a plugin you write will not run in a normal install.
The sections below describe the API so that plugins can be written against it once it is wired in.
Until then, extend the platform with a [declarative service](../services/declarative-services.md),
which needs no code.

## Where plugins go

`PluginManager` looks for plugins in `src/php/plugins/<PluginName>/<PluginName>.php` (one folder per
plugin, one file per folder). The class name is read from the file: it must be declared as
`class <Name> extends Plugin`.

## The base class

Extend `Core\Plugin` and implement:

| Method | Purpose |
|---|---|
| `getPluginName(): string` | Required. The plugin's name. |
| `getVersion()`, `getDescription()`, `getAuthor()`, `getRequiredVersion()` | Metadata shown in the plugin list. |
| `activate(): bool`, `deactivate(): void` | Called when an administrator turns the plugin on or off. |
| `onRegisterHooks(): void` | Register callbacks here. |

Helpers available to a plugin: `registerHook($name, $callback, $priority)`, `getSetting($key, $default)`,
`setSetting($key, $value)`, and `getDatabase()`. Hooks named `admin_menu` and `api_routes` are the
ones the base class uses to add a menu item or an API route.

## Hooks

`PluginManager::executeHook($name, $data)` runs every callback for a hook in priority order (lower
number first, default 10) and passes the data through each one. The callers that fire the hooks are
not yet part of the request path, so a hook registered today is never run.

## Installing from a zip

`PluginManager::installPlugin($zipFile)` unpacks a zip into the plugin folder. It is not available to
end users, and it has not been reviewed as a security boundary. Only install plugins whose source you
have read.

## Testing a plugin

Put tests in `tests/Unit/Plugins/`. Use `tests/Support/SqliteDatabase.php` for a real database layer
without MySQL. Run `php -d extension=pdo_sqlite vendor/bin/phpunit tests/Unit/Plugins`.
