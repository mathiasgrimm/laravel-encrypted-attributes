# Migrating to Laravel's built-in `encrypted` cast

This guide moves a model from `HasEncryptedAttributes` to Laravel's own
[encrypted casting](https://laravel.com/docs/eloquent-mutators#encrypted-casting).
Your existing data stays readable: the package wrote `<env>.<ciphertext>`,
the built-in cast reads `<ciphertext>`, and both use the same application
key, so converting a value only means removing its prefix.

## 1. Find what uses the package

```bash
grep -rn "HasEncryptedAttributes" app/
grep -rnE "_(decrypted|environment|raw)\b" app/ resources/ routes/ config/ tests/
```

Note every model that uses the trait and every column listed in its
`$encrypted` property. You need that list in step 3.

## 2. Change the models

Before:

```php
use MathiasGrimm\LaravelEncryptedAttributes\HasEncryptedAttributes;

class Tenant extends Model
{
    use HasEncryptedAttributes;

    protected $encrypted = [
        'access_token_github',
    ];
}
```

After:

```php
class Tenant extends Model
{
    protected $hidden = [
        'access_token_github',
    ];

    protected function casts(): array
    {
        return [
            'access_token_github' => 'encrypted',
        ];
    }
}
```

On Laravel 10 or older, use the `protected $casts = [...]` property instead
of the `casts()` method.

`$hidden` keeps the value out of `toArray()`, `toJson()` and logged models,
which is what the package's "encrypted by default" behaviour was protecting.
It does not change direct reads: `$tenant->access_token_github` now returns
the plaintext.

Then update the call sites the grep found:

| Before | After |
| --- | --- |
| `$tenant->access_token_github_decrypted` | `$tenant->access_token_github` |
| `$tenant->access_token_github` (expecting ciphertext) | `$tenant->getRawOriginal('access_token_github')`, or rethink why you need ciphertext |
| `$tenant->access_token_github_raw = $ciphertext` | `$tenant->setRawAttributes([...] + $tenant->getAttributes())`, or a query builder update |
| `$tenant->access_token_github_environment` | No replacement. See "The environment prefix" below. |

## 3. Convert the stored values

Copy [`stubs/migrate_encrypted_attributes_to_native_cast.php`](stubs/migrate_encrypted_attributes_to_native_cast.php)
into `database/migrations/` with a timestamped name, and list your tables and
columns in its `$columns` property:

```php
private array $columns = [
    'tenants' => ['access_token_github', 'access_token_facebook'],
];
```

For each value the migration:

- removes the environment prefix, up to the last dot, so environments with a
  dot in their name are handled;
- encrypts `''` and `'0'`, which the package stored in plaintext;
- leaves `null` and values already in the built-in format alone, so running
  it twice is harmless;
- checks that the result decrypts with your current key, including keys in
  `APP_PREVIOUS_KEYS`.

It checks every value before it changes any. If one cannot be converted
safely, it throws, lists the rows, and writes nothing. Two kinds of value are
reported:

- **Encrypted twice.** Assigning an encrypted value back to the attribute
  (`$m->token = $m->token`, or `fill($other->toArray())`) encrypted it again.
  Fix each row by hand: set the column to that row's
  `<attribute>_decrypted` value, read with the old package, and run the
  migration again.
- **Neither legacy nor native ciphertext.** Usually plaintext written through
  `<attribute>_raw`, `insert()`, `upsert()` or a query builder update, which
  the package never encrypted. Check the rows, then set
  `$encryptUnrecognisedValues = true` to encrypt them as plaintext. A value
  encrypted with a key you no longer have is reported the same way. Do not
  encrypt it as plaintext: restore the key into `APP_PREVIOUS_KEYS` first.

Run it locally against a copy of production data before you deploy.

## 4. Deploy the code and the data together

The old code cannot read converted values (`<attribute>_decrypted` throws
`NoEnvironmentDefinedException`), and the new code cannot read unconverted
ones (the cast throws `DecryptException`). Ship the model changes and the
migration in the same deploy, and keep the window between them short:

```bash
php artisan down
php artisan migrate --force
# activate the new release
php artisan up
```

If you deploy without downtime, expect `DecryptException`s for the few
seconds between the migration and the new release going live.

The migration's `down()` puts a prefix back so the package can read the data
again. It uses the current `APP_ENV`, so the environment each value was
originally written in is lost.

## 5. Remove the package

```bash
composer remove mathiasgrimm/laravel-encrypted-attributes
```

## The environment prefix

The prefix was meant to tell you which environment a value came from, for
example to block writes to a third-party API from a production token copied
into a local database. It was never a safe signal: it sat outside the
encrypted payload, so anyone who could edit the column could change it. Use
these instead:

1. **A different `APP_KEY` in every environment.** A production value copied
   into another environment then fails to decrypt instead of being used.
   Keep production keys out of other environments' `APP_PREVIOUS_KEYS` too.
2. **Scrub credentials** when you copy production data into another
   environment.
3. **Use sandbox or read-only credentials** outside production, enforced by
   the provider.
4. If you still need to record where a value came from, store it inside the
   encrypted payload, where it cannot be changed unnoticed:

   ```php
   protected function casts(): array
   {
       return ['github_credentials' => 'encrypted:array'];
   }

   $tenant->github_credentials = [
       'token' => $token,
       'environment' => app()->environment(),
   ];
   ```

## Using a custom encrypter

If you call `Model::encryptUsing()`, the built-in cast uses that encrypter,
but the package and this migration use the `Crypt` facade. Change the
migration's `Crypt::` calls to your encrypter before running it.
