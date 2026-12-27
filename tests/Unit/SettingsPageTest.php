<?php

require_once __DIR__ . '/../settings.php';

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Mappings\MappingChange;
use Elcreator\aFina\Mappings\MappingQuery;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Support\Facades\DB;

/**
 * The module's setting history tab and the preview before a connection or mapping is saved: the page shows what would
 * change and who is affected, never a hidden value, and saves only what was previewed.
 */

beforeEach(function () {
    $this->app = afinaSettingsBoot();
    $this->connection = afinaFakeConnection();
    $this->mappings = $this->app->make(MappingRepository::class);
    $this->repo = $this->app->make(ConnectionRepository::class);
    $this->mappings->put(new MappingChange('tax', 'SK', ['code' => 'S20', 'api_token' => AFINA_MCP_MARKER], $this->connection->id(), 'live'));
    $this->html = static fn (array $query = []) => (string) afinaManagerGet(['tab' => 'settings'] + $query)->getContent();
    $this->mapping = fn () => $this->mappings->getExact(new MappingQuery('tax', 'SK', $this->connection->id(), 'live'));
    $this->preview = fn (array $fields) => afinaManagerPost('settingPreview', $fields + ['return' => 'connection=' . $this->connection->id()]);
    // A mapping value without a hidden part.
    $this->plainMapping = fn (string $value) => ['form' => 'mapping', 'connection' => $this->connection->id(), 'domain' => 'product_sku', 'key' => 'A-1', 'value' => $value];
    $this->token = static function (string $html): string {
        preg_match('/name="token" value="([^"]+)"/', $html, $m);

        return $m[1] ?? '';
    };
});

afterEach(function () {
    Carbon::setTestNow();
    unset($_SESSION['_token'], $_SESSION['mgrValidated']);
});

function afinaNotice(Symfony\Component\HttpFoundation\Response $response): ?string
{
    parse_str((string) parse_url($response->headers->get('Location', ''), PHP_URL_QUERY), $query);

    return $query['notice'] ?? null;
}

it('shows a viewer only a note, and refuses their previews and cancels', function () {
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW]);
    $page = afinaManagerGet(['tab' => 'settings']);
    $preview = ($this->preview)(($this->plainMapping)('9'));
    $cancel = afinaManagerPost('settingCancel', ['change' => '1', 'reason' => 'x']);

    expect($page->getStatusCode())->toBe(200)->and($page->getContent())->toContain('needs the &quot;Manage aFina&quot; permission')->not->toContain('settings/cancel')
        ->and($preview->getStatusCode())->toBe(403)->and($cancel->getStatusCode())->toBe(403)
        ->and(DB::table('afina_setting_changes')->where('origin', 'decision')->count())->toBe(0);
});

it('sends the connection and mapping forms to the preview, with the secrets in a form of their own', function () {
    $mappings = (string) afinaManagerGet(['tab' => 'mappings', 'connection' => $this->connection->id()])->getContent();
    $connection = (string) afinaManagerGet(['tab' => 'connections', 'edit' => $this->connection->id()])->getContent();

    expect($mappings)->toContain('settings/preview')->not->toContain('mappings/save')->not->toContain('mappings/delete')->toContain('Review before saving')
        ->and($connection)->toContain('settings/preview')->toContain('Review before saving')->toContain('Start on a later day')
        // Credentials are no setting: they go on their own, as before.
        ->and($connection)->toMatch('~action="[^"]*connections/save">\s*<input type="hidden" name="_token"[^>]*>\s*<input type="hidden" name="return"[^>]*>\s*<input type="hidden" name="action" value="credentials">~')
        ->and($connection)->not->toContain(AFINA_MCP_MARKER);
});

it('previews a mapping before it is saved and saves nothing yet', function () {
    $before = afinaRows('afina_mappings', 'afina_setting_changes', 'afina_setting_revisions');
    $page = ($this->preview)(($this->plainMapping)('17'));
    $html = (string) $page->getContent();

    expect($page->getStatusCode())->toBe(200)
        ->and($html)->toContain('Review the change')->toContain('Nothing is saved yet')->toContain('The change takes effect at once')
        ->toContain('product_sku:A-1')->toContain('Who is affected')->toContain('Confirm and save')
        ->not->toContain('aFina::')->not->toContain('ui_set_')
        ->and(($this->token)($html))->not->toBe('')
        ->and(afinaRows('afina_mappings', 'afina_setting_changes', 'afina_setting_revisions'))->toBe($before);
});

it('saves a previewed mapping with the form\'s own save, which also wakes what waited for it', function () {
    $fields = ($this->plainMapping)('17');
    $token = ($this->token)((string) ($this->preview)($fields)->getContent());
    $saved = afinaManagerPost('settingConfirm', $fields + ['token' => $token, 'reason' => 'ERP product 17', 'return' => 'connection=' . $this->connection->id()]);

    expect($saved->getStatusCode())->toBe(303)->and(afinaNotice($saved))->toBe('mapping_saved')
        ->and($this->mappings->getExact(new MappingQuery('product_sku', 'A-1', $this->connection->id(), 'live'))->value)->toBe('17')
        // The form's own save, as before: origin direct.
        ->and(DB::table('afina_setting_changes')->where('origin', 'direct')->exists())->toBeTrue();
});

it('shows the preview again, with what changed, when the setting moved after it', function () {
    $fields = ($this->plainMapping)('17');
    $token = ($this->token)((string) ($this->preview)($fields)->getContent());
    $this->mappings->put(new MappingChange('product_sku', 'A-1', '18', $this->connection->id(), 'live'));
    $stale = afinaManagerPost('settingConfirm', $fields + ['token' => $token, 'reason' => 'x']);

    expect($stale->getStatusCode())->toBe(409)->and($stale->getContent())->toContain('The settings changed since the preview')->toContain('Review the change')
        ->and($this->mappings->getExact(new MappingQuery('product_sku', 'A-1', $this->connection->id(), 'live'))->value)->toBe('18');
});

it('never carries a hidden value from the preview to the confirmation: it is entered again', function () {
    $fields = ['form' => 'mapping', 'connection' => $this->connection->id(), 'domain' => 'tax', 'key' => 'SK', 'json' => '1', 'value' => '{"code":"S23","api_token":"a-typed-token"}'];
    $html = (string) ($this->preview)($fields)->getContent();

    expect($html)->not->toContain(AFINA_MCP_MARKER)->not->toContain('a-typed-token')
        // A hidden value that changes is not shown: it is to be entered again.
        ->toContain('A hidden value changes')->toContain('enter the value again')->toContain('name="value" value=""');

    $same = ['value' => '{"code":"S23","api_token":"********"}'] + $fields;
    $html = (string) ($this->preview)($same)->getContent();

    expect($html)->not->toContain(AFINA_MCP_MARKER)->toContain('enter the whole value again')->toContain('Confirm and save')->not->toContain('A hidden value changes')
        ->toContain('name="value" value=""');
});

it('keeps a typed secret out of the page when the value it came with is refused', function () {
    $secret = 'a-typed-secret-' . 'value';
    $opaque = 'Qm9vZ3lHb2F0c0FyZUZ1bm55' . 'MTIzNDU2Nzg5MAx7Kp';
    // Each is refused: a mask with nothing stored to fill it in, or a value the setting does not accept.
    $refused = [
        ($this->plainMapping)('{"note":"********","api_token":"' . $secret . '"}') + ['json' => '1'],
        // Hidden for its shape, not its name.
        ($this->plainMapping)('{"note":"********","ref":"' . $opaque . '"}') + ['json' => '1'],
        ($this->plainMapping)('{"pad":"' . str_repeat('x', 4200) . '","api_token":"' . $secret . '"}') + ['json' => '1'],
        ['form' => 'connection', 'action' => 'update', 'connection' => $this->connection->id(), 'expected_revision' => (string) $this->connection->configRevision(),
            'config' => ['base_url' => 'https://erp.example.test', 'note' => '********', 'signing_secret' => $secret]],
        ['form' => 'connection', 'action' => 'update', 'connection' => 'no-such-connection', 'config' => ['base_url' => 'https://erp.example.test', 'signing_secret' => $secret]],
        // A name with a slash is one place, written escaped.
        ['form' => 'connection', 'action' => 'update', 'connection' => $this->connection->id(), 'expected_revision' => (string) $this->connection->configRevision(),
            'config' => ['base_url' => 'https://erp.example.test', 'hook/signing_secret' => $secret]],
        // Not JSON: back to the form, which is not filled in again.
        ($this->plainMapping)('{"api_token":"' . $secret . '"') + ['json' => '1'],
    ];

    foreach ($refused as $i => $fields) {
        $html = (string) ($this->preview)($fields)->getContent();

        expect(str_contains($html, $secret) || str_contains($html, $opaque))->toBeFalse("case {$i} shows the secret")
            ->and($html)->not->toContain('Confirm and save');
    }

    // Refused at the confirmation (the preview offered none), which shows the preview again.
    $refusedAtConfirm = afinaManagerPost('settingConfirm', $refused[0] + ['token' => 'x', 'reason' => 'x', 'return' => 'connection=' . $this->connection->id()]);

    expect($refusedAtConfirm->getStatusCode())->toBe(409)->and(str_contains((string) $refusedAtConfirm->getContent(), $secret))->toBeFalse();
});

it('refuses a mask re-entered as the value, and saves the whole value entered again', function () {
    $fields = ['form' => 'mapping', 'connection' => $this->connection->id(), 'domain' => 'tax', 'key' => 'SK', 'json' => '1', 'value' => '{"code":"S23","api_token":"********"}',
        'expected_revision' => (string) ($this->mapping)()->revision];
    $token = ($this->token)((string) ($this->preview)($fields)->getContent());
    $masked = afinaManagerPost('settingConfirm', $fields + ['token' => $token, 'reason' => 'x']);
    $stored = fn () => ($this->mapping)()->value;

    expect($masked->getStatusCode())->toBe(422)->and($masked->getContent())->toContain('holds the mask of a hidden value')->not->toContain(AFINA_MCP_MARKER)
        ->and($stored())->toBe(['code' => 'S20', 'api_token' => AFINA_MCP_MARKER]);

    $whole = ['value' => '{"code":"S23","api_token":"' . AFINA_MCP_MARKER . '"}'] + $fields;
    $saved = afinaManagerPost('settingConfirm', $whole + ['token' => $token, 'reason' => 'VAT 23']);

    expect(afinaNotice($saved))->toBe('mapping_saved')->and($stored())->toBe(['code' => 'S23', 'api_token' => AFINA_MCP_MARKER]);
});

it('saves secrets with a form of their own, and only the settings with the previewed change', function () {
    $secrets = afinaManagerPost('connectionSave', ['action' => 'credentials', 'connection' => $this->connection->id(), 'credentials_revision' => (string) $this->repo->get($this->connection->id())->credentialsRevision(),
        'credentials' => ['api_key' => 'a-new-key']]);
    $revision = $this->repo->get($this->connection->id())->credentialsRevision();
    $settings = ['form' => 'connection', 'action' => 'credentials', 'connection' => $this->connection->id(), 'expected_revision' => (string) $this->repo->get($this->connection->id())->configRevision(),
        'config' => ['base_url' => 'https://erp.example.test', 'timeout' => '30']];
    $token = ($this->token)((string) ($this->preview)($settings)->getContent());
    $saved = afinaManagerPost('settingConfirm', $settings + ['token' => $token, 'reason' => 'ERP limit', 'credentials' => ['api_key' => 'sneaked-in']]);

    expect(afinaNotice($secrets))->toBe('connection_credentials')->and(afinaNotice($saved))->toBe('connection_update')
        // Neither the credentials posted along nor the action a form names are taken on.
        ->and($this->repo->get($this->connection->id())->credentialsRevision())->toBe($revision)
        ->and($this->repo->credentials($this->connection->id())['api_key'])->toBe('a-new-key')
        ->and($this->repo->get($this->connection->id())->config()['timeout'])->toBe(30);
});

it('does not offer to plan a change of a hidden value, which cannot wait for its day', function () {
    $fields = ['form' => 'mapping', 'connection' => $this->connection->id(), 'domain' => 'tax', 'key' => 'SK', 'json' => '1', 'value' => '{"code":"S23","api_token":"a-typed-token"}',
        'effective_on' => '2027-01-01', 'time_zone' => 'Europe/Bratislava'];
    $html = (string) ($this->preview)($fields)->getContent();

    expect($html)->toContain('A hidden value cannot wait for a date')->not->toContain('Confirm and plan')->not->toContain('a-typed-token')->not->toContain(AFINA_MCP_MARKER);
});

it('plans a change for a business day, shows it with its settings and withdraws it', function () {
    $fields = ($this->plainMapping)('17') + ['effective_on' => '2027-01-01', 'time_zone' => 'Europe/Bratislava'];
    $html = (string) ($this->preview)($fields)->getContent();
    $planned = afinaManagerPost('settingConfirm', $fields + ['token' => ($this->token)($html), 'reason' => 'New year']);

    expect($html)->toContain('starts on 2027-01-01')->toContain('Europe/Bratislava')->toContain('Confirm and plan')
        ->and($planned->getStatusCode())->toBe(303)->and(afinaNotice($planned))->toBe('setting_planned')
        ->and($this->mappings->getExact(new MappingQuery('product_sku', 'A-1', $this->connection->id(), 'live')))->toBeNull();

    $tab = ($this->html)();

    expect($tab)->toContain('Planned changes')->toContain('2027-01-01')->toContain('product_sku:A-1')->toContain('New year')->toContain('settings/cancel');

    $id = (int) DB::table('afina_setting_changes')->where('status', 'scheduled')->value('id');
    $cancelled = afinaManagerPost('settingCancel', ['change' => (string) $id, 'reason' => 'Not needed']);

    expect(afinaNotice($cancelled))->toBe('setting_cancelled')
        ->and(DB::table('afina_setting_changes')->where('id', $id)->value('status'))->toBe('cancelled')
        ->and(($this->html)(['change' => $id]))->toContain('Withdrawn')->toContain('Not needed');
});

it('asks for the time zone with the date, and for a reason at the confirmation', function () {
    $noZone = ($this->preview)(($this->plainMapping)('17') + ['effective_on' => '2027-01-01']);
    $fields = ($this->plainMapping)('17') + ['effective_on' => '2027-01-01', 'time_zone' => 'Europe/Bratislava'];
    $token = ($this->token)((string) ($this->preview)($fields)->getContent());
    $noReason = afinaManagerPost('settingConfirm', $fields + ['token' => $token]);

    expect($noZone->getStatusCode())->toBe(422)->and($noZone->getContent())->toContain('time zone of the business')
        // Back on the form it came from.
        ->and($noZone->getContent())->toContain('mapping')
        ->and($noReason->getStatusCode())->toBe(422)->and($noReason->getContent())->toContain('Enter a reason')
        ->and(DB::table('afina_setting_changes')->where('origin', 'decision')->count())->toBe(0);
});

it('previews and saves the settings of a connection, not its credentials', function () {
    $fields = ['form' => 'connection', 'action' => 'update', 'connection' => $this->connection->id(), 'expected_revision' => (string) $this->connection->configRevision(),
        'config' => ['base_url' => 'https://erp.example.test', 'timeout' => '30']];
    $page = ($this->preview)($fields);
    $html = (string) $page->getContent();

    expect($page->getStatusCode())->toBe(200)->and($html)->toContain('/timeout')->toContain('Confirm and save')->not->toContain(AFINA_MCP_MARKER)
        ->and($this->repo->get($this->connection->id())->config())->not->toHaveKey('timeout');

    $saved = afinaManagerPost('settingConfirm', $fields + ['token' => ($this->token)($html), 'reason' => 'ERP limit', 'credentials' => ['api_key' => AFINA_MCP_MARKER . '-new']]);

    expect(afinaNotice($saved))->toBe('connection_update')
        ->and($this->repo->get($this->connection->id())->config()['timeout'])->toBe(30);
    // A credential posted with the settings is not part of the preview or of what the form saves.
    expect(str_contains($html, AFINA_MCP_MARKER))->toBeFalse();
});

it('plans the settings of a connection for a day, and the change waits until then', function () {
    $fields = ['form' => 'connection', 'action' => 'update', 'connection' => $this->connection->id(), 'expected_revision' => (string) $this->connection->configRevision(),
        'config' => ['base_url' => 'https://erp.example.test', 'timeout' => '30'], 'effective_on' => '2027-01-01', 'time_zone' => 'Europe/Bratislava'];
    $html = (string) ($this->preview)($fields)->getContent();
    $planned = afinaManagerPost('settingConfirm', $fields + ['token' => ($this->token)($html), 'reason' => 'New limit from January']);

    expect(afinaNotice($planned))->toBe('setting_planned')->and($this->repo->get($this->connection->id())->config())->not->toHaveKey('timeout');

    Carbon::setTestNow('2026-12-31 23:00:30');
    afinaSettings()->activateDue();

    expect($this->repo->get($this->connection->id())->config()['timeout'])->toBe(30);
});

it('previews the removal of a mapping and takes a change back from the history', function () {
    $fields = ['form' => 'mapping_delete', 'connection' => $this->connection->id(), 'domain' => 'tax', 'key' => 'SK', 'expected_revision' => (string) ($this->mapping)()->revision];
    $html = (string) ($this->preview)($fields)->getContent();

    expect($html)->toContain('removed')->not->toContain(AFINA_MCP_MARKER)->toContain('Confirm and save');

    $deleted = afinaManagerPost('settingConfirm', $fields + ['token' => ($this->token)($html), 'reason' => 'Not used any more', 'confirm' => '1']);

    expect(afinaNotice($deleted))->toBe('mapping_deleted')->and(($this->mapping)()?->tombstone)->toBeTrue();
    $this->mappings->put(new MappingChange('tax', 'SK', ['code' => 'S20', 'api_token' => AFINA_MCP_MARKER], $this->connection->id(), 'live', expectedRevision: ($this->mapping)()->revision));

    $this->mappings->put(new MappingChange('product_sku', 'A-1', '17', $this->connection->id(), 'live'));
    $this->mappings->put(new MappingChange('product_sku', 'A-1', '18', $this->connection->id(), 'live', expectedRevision: 1));
    $id = (int) DB::table('afina_setting_changes')->orderByDesc('id')->value('id');
    $detail = ($this->html)(['change' => $id]);

    expect($detail)->toContain('Change ' . $id)->toContain('Versions made by this change')->toContain('Review taking it back');

    $revert = afinaManagerPost('settingPreview', ['form' => 'revert', 'change' => (string) $id]);
    $reverted = afinaManagerPost('settingConfirm', ['form' => 'revert', 'change' => (string) $id, 'token' => ($this->token)((string) $revert->getContent()), 'reason' => 'Wrong code']);

    expect($revert->getContent())->toContain('Confirm and take back')->toContain('stores the settings and their versions only')
        ->and(afinaNotice($reverted))->toBe('setting_reverted')
        ->and($this->mappings->getExact(new MappingQuery('product_sku', 'A-1', $this->connection->id(), 'live'))->value)->toBe('17')
        ->and(($this->html)())->toContain('takes back change ' . $id)->not->toContain(AFINA_MCP_MARKER);
});

it('lists the latest changes with their origin and never a secret', function () {
    $this->repo->upsert(new Elcreator\aFina\Connections\ConnectionChange('fakeerp', '', 'live', 'acme', 'active',
        ['base_url' => 'https://erp.example.test', 'webhook_secret' => AFINA_MCP_MARKER], $this->repo->get($this->connection->id())->configRevision()));
    $tab = ($this->html)();
    $detail = ($this->html)(['change' => (int) DB::table('afina_setting_changes')->orderByDesc('id')->value('id')]);

    expect($tab)->toContain('Latest changes')->toContain('Saved at once')
        ->not->toContain(AFINA_MCP_MARKER)->not->toContain('aFina::')->not->toContain('ui_set_')
        ->and($detail)->not->toContain(AFINA_MCP_MARKER)->toContain('********');
});

it('offers the time zone of a planned change as a list, which the page carries once', function () {
    $this->mappings->put(new MappingChange('product_sku', 'A-1', 'ONE', $this->connection->id(), 'live'));
    $this->mappings->put(new MappingChange('product_sku', 'A-2', 'TWO', $this->connection->id(), 'live'));
    $html = (string) afinaManagerGet(['tab' => 'mappings', 'connection' => $this->connection->id()])->getContent();

    // Two forms in every row and the one for a new mapping.
    expect(substr_count($html, '<select name="time_zone" data-af-zones>'))->toBeGreaterThanOrEqual(5)
        ->and(preg_replace('~<noscript>.*?</noscript>~s', '', $html))->not->toContain('<input type="text" name="time_zone"')
        ->and(substr_count($html, '<option value="America/Chicago">'))->toBe(1)
        ->and(substr_count($html, '<noscript><input type="text" name="time_zone"'))->toBeGreaterThanOrEqual(5)
        ->and(substr_count($html, '<template id="af-zones">'))->toBe(1);
});

it('keeps the time zone that was entered selected, also an older name that is no longer listed', function (string $zone) {
    $html = (string) ($this->preview)(($this->plainMapping)('NEW') + ['effective_on' => Carbon::now()->addYear()->format('Y-m-d'), 'time_zone' => $zone])->getContent();

    expect($html)->toContain('<option value="' . $zone . '" selected>' . $zone . '</option>');
})->with(['Europe/Bratislava', 'Europe/Kiev']);
