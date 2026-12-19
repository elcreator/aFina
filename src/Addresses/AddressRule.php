<?php

namespace Elcreator\aFina\Addresses;

use Carbon\Carbon;
use Elcreator\aFina\Security\SecretMask;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Whether every order needs the payer's complete address (AddressCheck) at checkout, before a new payment and before a
 * document. On from the start in a new installation; on a site that ran before the rule existed the owner switches it
 * on after checking the checkout. There is no way back: nothing here switches it off. Money received is never refused.
 */
final class AddressRule
{
    private const TABLE = 'afina_order_address_rule';

    private bool $installed = false;

    /** False also before the migrations have run. */
    public function enforced(): bool
    {
        return $this->enforcedAt() !== null;
    }

    public function enforcedAt(): ?Carbon
    {
        $at = $this->row()?->enforced_at;

        return $at === null ? null : Carbon::parse((string) $at);
    }

    /** @return object{enforced_at: ?string, enforced_by: ?string, reason: ?string, before: ?string, noted_at: ?string, created_at: ?string}|null */
    public function row(): ?object
    {
        return $this->installed() ? DB::table(self::TABLE)->where('id', 1)->first() : null;
    }

    /**
     * @param string $by `manager:5`, `console`, or what made it required, such as `issuer:fakturoid`
     * @return bool whether it was off until now
     */
    public function switchOn(string $by, string $reason = ''): bool
    {
        $by = mb_strcut(trim($by), 0, 64);

        if ($by === '') {
            throw new \InvalidArgumentException('Switching the address rule on needs who did it.');
        }

        if (!$this->installed()) {
            throw new \RuntimeException('Run the aFina migrations first.');
        }

        $now = Carbon::now();
        DB::table(self::TABLE)->insertOrIgnore(['id' => 1, 'created_at' => $now, 'updated_at' => $now]);

        return DB::table(self::TABLE)->where('id', 1)->whereNull('enforced_at')->update([
            'enforced_at' => $now, 'enforced_by' => $by, 'reason' => trim($reason) === '' ? null : SecretMask::redact(trim($reason), 500), 'updated_at' => $now,
        ]) === 1;
    }

    /** Remembers that an operator saw that aFina switched the rule on by itself. */
    public function note(): void
    {
        DB::table(self::TABLE)->where('id', 1)->whereNull('noted_at')->update(['noted_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
    }

    /** @return array{rules: bool, connections: list<string>} what already issued documents when a running site got the rule */
    public function before(): array
    {
        $before = json_decode((string) $this->row()?->before, true);

        return ['rules' => ($before['rules'] ?? false) === true, 'connections' => array_map('strval', (array) ($before['connections'] ?? []))];
    }

    /** Whether live rules for who issues documents would switch it on (AddressDuty): it is off and there were none before. */
    public function awaitsIssuerRules(): bool
    {
        return $this->row() !== null && !$this->enforced() && !$this->before()['rules'];
    }

    private function installed(): bool
    {
        return $this->installed = $this->installed || Schema::hasTable(self::TABLE);
    }
}
