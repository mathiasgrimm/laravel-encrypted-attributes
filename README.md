# Laravel Encrypted Attributes

> [!WARNING]
> **This package is abandoned and will receive no further releases.** Use
> Laravel's built-in [`encrypted` cast](https://laravel.com/docs/eloquent-mutators#encrypted-casting)
> together with `$hidden` instead. [MIGRATING.md](MIGRATING.md) explains how to
> switch and includes a migration that converts your stored data.

## Why

The package set out to keep encrypted attributes encrypted unless you asked
for the plaintext. Laravel already covers what matters here:

- `'encrypted'` in `casts()` encrypts at rest and handles key rotation through
  `APP_PREVIOUS_KEYS`.
- `$hidden` keeps the value out of `toArray()`, `toJson()` and logged models.

The package also has known defects that put plaintext in the database, or
present it as encrypted:

- `'0'`, `0`, `''` and `false` are stored unencrypted.
- `<attribute>_raw` stores whatever it is given, including plaintext.
- An encrypted attribute whose own name ends in `_raw` is never encrypted.
- Writing through a JSON path (`payload->token`) stores plaintext.
- Assigning an encrypted value back to the attribute (`$m->token = $m->token`)
  encrypts it a second time.
- Reading an ordinary column whose name ends in `_environment` or `_decrypted`
  throws.
- An `APP_ENV` containing a dot makes values written there undecryptable.
- The environment prefix is not covered by the encryption, so anyone who can
  edit the column can change it. Do not use it for access decisions.

If you use the package, check your data for these cases while migrating. The
migration in [MIGRATING.md](MIGRATING.md) reports them.

## Existing installs

`v1.0.0` stays installable, so existing applications keep working. The
original documentation is at
[v1.0.0](https://github.com/mathiasgrimm/laravel-encrypted-attributes/tree/v1.0.0).

## License

MIT.
