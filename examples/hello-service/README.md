# Hello service

The smallest useful declarative service. It shows the three parts of a service definition
(see [docs/services/declarative-services.md](../../docs/services/declarative-services.md)):

- `service.json`: the form, the states, who may move a case, and the messages to send.
- `run.php`: walks the workflow in memory and prints each step. It needs no database.

```
php examples/hello-service/run.php
```

To store real cases, submit the definition through `Core\Declarative\ServiceRuntime` after the
migrations have run (`php bin/tpt migrate`). The runtime checks the same rules this script checks,
and it writes each change to the database inside a transaction.

To make your own service, copy `service.json`, change the `id`, and run the template tests:
`php -d extension=pdo_sqlite vendor/bin/phpunit tests/Unit/Declarative`.
