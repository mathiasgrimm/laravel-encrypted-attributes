<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/*
 * Converts values written by mathiasgrimm/laravel-encrypted-attributes
 * ("<env>.<ciphertext>") to the format of Laravel's built-in `encrypted`
 * cast ("<ciphertext>").
 *
 * Copy this file into database/migrations, list your tables and columns
 * in $columns, and deploy it together with the model changes described
 * in MIGRATING.md. It assumes each table has an auto-incrementing `id`.
 *
 * It checks every value before changing any. If a value cannot be
 * converted safely, it throws and lists the rows, and nothing is written.
 */
return new class extends Migration
{
    /**
     * Every column that was listed in a model's $encrypted property.
     *
     * @var array<string, list<string>>
     */
    private array $columns = [
        // 'tenants' => ['access_token_github', 'access_token_facebook'],
    ];

    /**
     * Encrypt values that are neither legacy nor native ciphertext, on the
     * assumption that they are plaintext written through `<attribute>_raw`,
     * a query builder update or an import. Leave this false until you have
     * looked at the rows the first run reports.
     */
    private bool $encryptUnrecognisedValues = false;

    public function up(): void
    {
        $problems = [];

        $this->eachValue(function (string $table, int $id, string $column, $value) use (&$problems) {
            [$action, $reason] = $this->classify($value);

            if ($action === 'problem') {
                $problems[] = "{$table}.{$column} id {$id}: {$reason}";
            }
        });

        if ($problems !== []) {
            throw new RuntimeException(
                "Nothing was changed. These values cannot be converted safely:\n".implode("\n", $problems)
            );
        }

        DB::transaction(function () {
            $this->eachValue(function (string $table, int $id, string $column, $value) {
                [$action, $newValue] = $this->classify($value);

                if ($action === 'write') {
                    DB::table($table)->where('id', $id)->update([$column => $newValue]);
                }
            });
        });
    }

    /**
     * Puts the current environment back in front of every value. The
     * environment each value was originally written in is not restored.
     */
    public function down(): void
    {
        $prefix = config('app.env').'.';

        DB::transaction(function () use ($prefix) {
            $this->eachValue(function (string $table, int $id, string $column, $value) use ($prefix) {
                if ($value !== null) {
                    DB::table($table)->where('id', $id)->update([$column => $prefix.$value]);
                }
            });
        });
    }

    /**
     * @return array{0: 'skip'|'write'|'problem', 1: string|null}
     */
    private function classify($value): array
    {
        if ($value === null) {
            return ['skip', null];
        }

        $value = (string) $value;

        // The package stored falsy values without encrypting them.
        if ($value === '' || $value === '0') {
            return ['write', Crypt::encryptString($value)];
        }

        $ciphertext = $this->stripPrefix($value);

        if ($ciphertext !== null) {
            $plaintext = $this->tryDecrypt($ciphertext);

            if ($plaintext !== null) {
                $inner = $this->stripPrefix($plaintext);

                if ($inner !== null && $this->tryDecrypt($inner) !== null) {
                    return ['problem', 'encrypted twice (an encrypted value was assigned back to the attribute)'];
                }

                return ['write', $ciphertext];
            }
        } elseif ($this->tryDecrypt($value) !== null) {
            // Already in the native format.
            return ['skip', null];
        }

        if ($this->encryptUnrecognisedValues) {
            return ['write', Crypt::encryptString($value)];
        }

        return ['problem', 'neither legacy nor native ciphertext (plaintext, or encrypted with another key)'];
    }

    /**
     * Ciphertext is base64 and has no dots, so the prefix ends at the last
     * dot, even when the environment name itself contains one.
     */
    private function stripPrefix(string $value): ?string
    {
        $lastDot = strrpos($value, '.');

        return $lastDot === false ? null : substr($value, $lastDot + 1);
    }

    private function tryDecrypt(string $ciphertext): ?string
    {
        try {
            return Crypt::decryptString($ciphertext);
        } catch (DecryptException) {
            return null;
        }
    }

    private function eachValue(callable $callback): void
    {
        foreach ($this->columns as $table => $columns) {
            DB::table($table)
                ->select(['id', ...$columns])
                ->chunkById(500, function ($rows) use ($table, $columns, $callback) {
                    foreach ($rows as $row) {
                        foreach ($columns as $column) {
                            $callback($table, (int) $row->id, $column, $row->{$column});
                        }
                    }
                });
        }
    }
};
