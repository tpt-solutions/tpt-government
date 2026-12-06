# MySQL init scripts

Files in this folder run once, in name order, when the MySQL container first
starts with an empty data volume. Schema changes belong in
`src/php/migrations/` and are applied with the `migrator` stage, so this
folder is only for one-off setup such as extensions or extra users.
