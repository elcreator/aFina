<?php

require_once __DIR__ . '/../mcp.php';

use Carbon\Carbon;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Mcp\ToolProvider;
use Elcreator\aFina\Mcp\Tools;
use Elcreator\aFina\Privacy\CmsUsers;
use Elcreator\aFina\Security\Crypt;
use Elcreator\aFina\Security\CryptException;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Support\Facades\DB;

/** The personal data tools: off unless the owner turns them on, audited without the data. */

beforeEach(function () {
    $this->app = afinaMcpBoot();
    $this->app->make(SubscriptionRegistry::class)->subscribe('erp', [SubscriptionRegistry::ALL]);
    $this->event = afinaMcpEvent('42', 'CustomerUpdated', 'customer');
    $this->subject = ['local' => ['customer:42']];
});

afterEach(function () {
    Carbon::setTestNow();
});

it('is off by default: not listed, not shown, and a direct call is refused naming the setting', function () {
    foreach ([Tools\SubjectFindTool::class, Tools\SubjectExportTool::class, Tools\SubjectEraseTool::class, Tools\SubjectReviewTool::class, Tools\SubjectReviewRowTool::class,
        Tools\SubjectReviewKeepTool::class, Tools\SubjectReviewEraseTool::class] as $class) {
        $answer = afinaMcpCall($class, $this->subject + ['reason' => 'request', 'confirm' => true]);

        expect($answer['data'])->toMatchArray(['error' => 'refused'])
            ->and($answer['data']['message'])->toContain(Operations::SUBJECT_SETTING)
            ->and((new $class())->shouldRegister())->toBeFalse()
            ->and((new ToolProvider())->tools())->not->toContain($class);
    }

    expect(DB::table('afina_events')->where('event_id', $this->event)->value('payload'))->toContain(AFINA_MCP_MARKER)
        ->and(collect(afinaMcpLog()->records)->pluck('context.outcome')->all())->toBe(array_fill(0, 7, 'refused'));
});

it('finds and exports for a manager once enabled, and never logs the data', function () {
    $this->app['config']->set(Operations::SUBJECT_SETTING, true);

    $found = afinaMcpCall(Tools\SubjectFindTool::class, $this->subject)['data'];
    $exported = afinaMcpCall(Tools\SubjectExportTool::class, $this->subject + ['reason' => 'data subject request #12']);
    $noReason = afinaMcpCall(Tools\SubjectExportTool::class, $this->subject)['data'];
    $log = json_encode(afinaMcpLog()->records);

    expect($found['locations']['events'])->toBe(1)
        ->and($found['subject'])->toBe('hmac-sha256:' . $this->app->make(Crypt::class)->keyedHash(json_encode([['customer:42'], [], '']), 'mcp-subject'))
        ->and($found['subject'])->not->toContain(hash('sha256', json_encode([['customer:42'], [], ''])))
        ->and($exported['json'])->toContain(AFINA_MCP_MARKER . '@example.com')
        ->and($noReason['error'])->toBe('invalid')
        ->and((new Tools\SubjectExportTool())->shouldRegister())->toBeTrue()
        ->and(afinaMcpLog()->records[1]['context'])->toMatchArray(['tool' => 'afina.subject.export', 'actor_id' => 'mcp:5',
            'subject' => $found['subject'], 'reason' => 'data subject request #12', 'outcome' => 'ok'])
        ->and($log)->not->toContain(AFINA_MCP_MARKER)
        ->and($log)->not->toContain('customer:42');
});

it('erases only as a confirmed, reasoned, destructive call of a manager', function () {
    $this->app['config']->set(Operations::SUBJECT_SETTING, true);
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW]);
    $viewer = afinaMcpCall(Tools\SubjectEraseTool::class, $this->subject + ['reason' => 'request', 'confirm' => true])['data'];
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);
    $unconfirmed = afinaMcpCall(Tools\SubjectEraseTool::class, $this->subject + ['reason' => 'request'])['data'];
    $erased = afinaMcpCall(Tools\SubjectEraseTool::class, $this->subject + ['reason' => 'erasure request #12', 'confirm' => true])['data'];

    expect($viewer['error'])->toBe('forbidden')
        ->and($unconfirmed['error'])->toBe('invalid')
        ->and($erased['erasure']['summary']['events'])->toBe(1)
        ->and(DB::table('afina_events')->where('event_id', $this->event)->value('payload'))->not->toContain(AFINA_MCP_MARKER)
        ->and(DB::table('afina_erasures')->value('actor_id'))->toBe('mcp:5')
        ->and(Tools\SubjectEraseTool::reversible())->toBeFalse();
});

it('refuses rather than audit with a guessable hash when no aFina secret is configured', function () {
    $this->app['config']->set(Operations::SUBJECT_SETTING, true);
    $this->app->bind(Crypt::class, static fn () => throw new CryptException('No encryption key is configured.'));

    $answer = afinaMcpCall(Tools\SubjectFindTool::class, $this->subject)['data'];

    expect($answer['error'])->toBe('refused')
        ->and($answer['message'])->toContain('AFINA_SECRET')
        ->and(afinaMcpLog()->records[0]['context'])->toMatchArray(['subject' => null, 'outcome' => 'refused']);
});

it('refuses to erase and changes nothing when no erasure pepper is configured', function () {
    $this->app['config']->set(Operations::SUBJECT_SETTING, true);
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);
    $pepper = \Elcreator\aFina\Privacy\ErasurePepper::defaultFile();
    rename($pepper, $pepper . '.aside');

    try {
        $answer = afinaMcpCall(Tools\SubjectEraseTool::class, $this->subject + ['reason' => 'request', 'confirm' => true])['data'];
    } finally {
        rename($pepper . '.aside', $pepper);
    }

    expect($answer['error'])->toBe('refused')
        ->and($answer['message'])->toContain('AFINA_ERASURE_PEPPER')
        ->and(DB::table('afina_erasures')->count())->toBe(0)
        ->and(DB::table('afina_events')->where('event_id', $this->event)->value('payload'))->toContain(AFINA_MCP_MARKER);
});

it('refuses an empty or malformed subject', function () {
    $this->app['config']->set(Operations::SUBJECT_SETTING, true);

    foreach ([[], ['local' => ['42']], ['local' => 'customer']] as $subject) {
        try {
            \Elcreator\aFina\Mcp\AfinaTool::operations()->subjectFind($subject);
            $error = null;
        } catch (AdminFailure $e) {
            $error = $e->error;
        }

        expect($error)->toBe('invalid');
    }
});

it('returns the rows to review from find, export and erase', function () {
    $this->app['config']->set(Operations::SUBJECT_SETTING, true);
    DB::table('afina_webhook_receipts')->insert(['id' => afinaRowId('u1'), 'connection_id' => 'c1', 'provider' => 'stripe', 'dedup_key' => 'evt_u1', 'body_hash' => 'sha256:aa',
        'body_size' => 30, 'body' => '{"buyer":"42","name":"Secret Person"}', 'state' => 'processed', 'received_at' => Carbon::now()]);
    $row = [['id' => afinaRowId('u1'), 'reason' => 'bare_local_id']];

    $found = afinaMcpCall(Tools\SubjectFindTool::class, $this->subject)['data'];
    $exported = afinaMcpCall(Tools\SubjectExportTool::class, $this->subject + ['reason' => 'request'])['data'];
    $erased = afinaMcpCall(Tools\SubjectEraseTool::class, $this->subject + ['reason' => 'request', 'confirm' => true])['data'];

    expect($found['needs_review']['webhook_receipts']['rows'])->toBe($row)
        ->and(json_encode($found['needs_review']))->not->toContain('Secret Person')
        ->and($exported['export']['needs_review']['webhook_receipts']['rows'])->toBe($row)
        ->and($erased['erasure']['needs_review']['webhook_receipts']['rows'])->toBe($row);
});

function afinaQa23McpReceipt(string $id, string $body): void
{
    DB::table('afina_webhook_receipts')->insert(['id' => $id, 'connection_id' => 'c1', 'provider' => 'stripe', 'dedup_key' => 'evt_' . $id, 'body_hash' => 'sha256:aa',
        'body_size' => strlen($body), 'body' => $body, 'state' => 'processed', 'received_at' => Carbon::now()]);
}

it('pages through the rows to review of one location, audited with the location', function () {
    $this->app['config']->set(Operations::SUBJECT_SETTING, true);
    foreach ([afinaRowId('u1'), afinaRowId('u2'), afinaRowId('u3')] as $id) {
        afinaQa23McpReceipt($id, '{"buyer":"42","name":"Secret Person"}');
    }

    $first = afinaMcpCall(Tools\SubjectReviewTool::class, $this->subject + ['location' => 'webhook_receipts', 'limit' => 2])['data'];
    $second = afinaMcpCall(Tools\SubjectReviewTool::class, $this->subject + ['location' => 'webhook_receipts', 'after' => $first['next']])['data'];
    $bad = afinaMcpCall(Tools\SubjectReviewTool::class, $this->subject + ['location' => 'external_refs'])['data'];
    $found = afinaMcpCall(Tools\SubjectFindTool::class, $this->subject)['data'];

    expect($first['rows'])->toBe([['id' => afinaRowId('u1'), 'reason' => 'bare_local_id'], ['id' => afinaRowId('u2'), 'reason' => 'bare_local_id']])
        ->and($first['next'])->toBe(afinaRowId('u2'))
        ->and($second['rows'])->toBe([['id' => afinaRowId('u3'), 'reason' => 'bare_local_id']])
        ->and($second['next'])->toBeNull()
        ->and(json_encode([$first, $second]))->not->toContain('Secret Person')
        ->and($bad['error'])->toBe('invalid')
        ->and($found['needs_review']['webhook_receipts'])->toHaveKey('next')
        ->and(afinaMcpLog()->records[0]['context'])->toMatchArray(['tool' => 'afina.subject.review', 'location' => 'webhook_receipts', 'outcome' => 'ok']);
});

it('reads the stored content of a row on the subject\'s review list for an assistant to decide, audited without the data', function () {
    $this->app['config']->set(Operations::SUBJECT_SETTING, true);
    afinaQa23McpReceipt(afinaRowId('u1'), '{"buyer":"42","name":"Secret Person"}');
    afinaQa23McpReceipt(afinaRowId('t1'), '{"customer_id":"42","name":"Typed Person"}');
    afinaQa23McpReceipt(afinaRowId('n1'), '{"buyer":"7","name":"Other Person"}');
    $read = fn (string $id, array $extra = ['reason' => 'erasure request #12']) => afinaMcpCall(Tools\SubjectReviewRowTool::class,
        $this->subject + ['location' => 'webhook_receipts', 'id' => $id] + $extra)['data'];

    $listed = $read(afinaRowId('u1'));
    $typed = $read(afinaRowId('t1'));
    $other = $read(afinaRowId('n1'));
    $noReason = $read(afinaRowId('u1'), []);
    $log = afinaMcpLog()->records;

    expect($listed['row'])->toMatchArray(['id' => afinaRowId('u1'), 'reason' => 'bare_local_id', 'content' => ['body' => ['buyer' => '42', 'name' => 'Secret Person']]])
        ->and($listed['row']['version'])->toMatch('/^[0-9a-f]{64}$/')
        ->and($typed['error'])->toBe('refused')
        ->and($other['error'])->toBe('refused')
        ->and(json_encode([$typed, $other]))->not->toContain('Person')
        ->and($noReason['error'])->toBe('invalid')
        ->and($log[0]['context'])->toMatchArray(['tool' => 'afina.subject.review.row', 'actor_id' => 'mcp:5', 'subject' => $listed['subject'],
            'location' => 'webhook_receipts', 'id' => afinaRowId('u1'), 'outcome' => 'ok'])
        ->and($log[1]['context'])->toMatchArray(['id' => afinaRowId('t1'), 'outcome' => 'refused'])
        ->and(json_encode($log))->not->toContain('Secret Person')
        ->and((new Tools\SubjectReviewRowTool())->shouldRegister())->toBeTrue();
});

it('lists and reads the review rows of an erasure by its id, audited with the erasure', function () {
    $this->app['config']->set(Operations::SUBJECT_SETTING, true);
    afinaQa23McpReceipt(afinaRowId('u1'), '{"buyer":"42","name":"Secret Person"}');
    $erasure = afinaMcpCall(Tools\SubjectEraseTool::class, $this->subject + ['reason' => 'request', 'confirm' => true])['data']['erasure']['erasure_id'];

    $listed = afinaMcpCall(Tools\SubjectReviewTool::class, ['erasure' => $erasure, 'location' => 'webhook_receipts'])['data'];
    $read = afinaMcpCall(Tools\SubjectReviewRowTool::class, ['erasure' => $erasure, 'location' => 'webhook_receipts', 'id' => afinaRowId('u1'), 'reason' => 'request'])['data'];
    $unknown = afinaMcpCall(Tools\SubjectReviewTool::class, ['erasure' => 'nope', 'location' => 'webhook_receipts'])['data'];
    $findByErasure = afinaMcpCall(Tools\SubjectFindTool::class, ['erasure' => $erasure])['data'];

    expect($listed['rows'])->toBe([['id' => afinaRowId('u1'), 'reason' => 'bare_local_id']])
        ->and($listed['erasure'])->toBe($erasure)
        ->and($read['row']['content']['body']['name'])->toBe('Secret Person')
        ->and($unknown['error'])->toBe('invalid')
        ->and($findByErasure['error'])->toBe('invalid')
        ->and(afinaMcpLog()->records[2]['context'])->toMatchArray(['tool' => 'afina.subject.review.row', 'subject' => null, 'erasure' => $erasure, 'id' => afinaRowId('u1'), 'outcome' => 'ok']);
});

it('records review decisions via MCP: keep with a reason, erase only confirmed behind the destructive gate', function () {
    $this->app['config']->set(Operations::SUBJECT_SETTING, true);
    afinaQa23McpReceipt(afinaRowId('u1'), '{"buyer":"42","name":"Secret Person"}');
    afinaQa23McpReceipt(afinaRowId('u2'), '{"buyer":"42","name":"Other Person"}');
    $erasure = afinaMcpCall(Tools\SubjectEraseTool::class, $this->subject + ['reason' => 'request', 'confirm' => true])['data']['erasure']['erasure_id'];
    $row = fn (string $id) => ['erasure' => $erasure, 'location' => 'webhook_receipts', 'id' => $id];

    $unconfirmed = afinaMcpCall(Tools\SubjectReviewEraseTool::class, $row(afinaRowId('u1')) + ['reason' => 'the buyer is the subject'])['data'];
    $bySubject = afinaMcpCall(Tools\SubjectReviewEraseTool::class, $this->subject + ['location' => 'webhook_receipts', 'id' => afinaRowId('u1'), 'reason' => 'x', 'confirm' => true])['data'];
    $keepNoReason = afinaMcpCall(Tools\SubjectReviewKeepTool::class, $row(afinaRowId('u2')))['data'];
    $kept = afinaMcpCall(Tools\SubjectReviewKeepTool::class, $row(afinaRowId('u2')) + ['reason' => '42 is a quantity'])['data'];
    $noVersion = afinaMcpCall(Tools\SubjectReviewEraseTool::class, $row(afinaRowId('u1')) + ['reason' => 'the buyer is the subject', 'confirm' => true])['data'];
    $version = afinaMcpCall(Tools\SubjectReviewRowTool::class, $row(afinaRowId('u1')) + ['reason' => 'request'])['data']['row']['version'];
    $stale = afinaMcpCall(Tools\SubjectReviewEraseTool::class, $row(afinaRowId('u1')) + ['version' => str_repeat('0', 64), 'reason' => 'the buyer is the subject', 'confirm' => true])['data'];
    $erased = afinaMcpCall(Tools\SubjectReviewEraseTool::class, $row(afinaRowId('u1')) + ['version' => $version, 'reason' => 'the buyer is the subject', 'confirm' => true])['data'];
    $left = afinaMcpCall(Tools\SubjectReviewTool::class, ['erasure' => $erasure, 'location' => 'webhook_receipts'])['data'];

    expect($unconfirmed['error'])->toBe('invalid')
        ->and($bySubject['error'])->toBe('invalid')
        ->and($keepNoReason['error'])->toBe('invalid')
        ->and($noVersion['error'])->toBe('invalid')
        ->and($stale['error'])->toBe('invalid')
        ->and($kept['decision'])->toMatchArray(['id' => afinaRowId('u2'), 'decision' => 'keep'])
        ->and($erased['decision'])->toMatchArray(['id' => afinaRowId('u1'), 'decision' => 'erase'])
        ->and(DB::table('afina_webhook_receipts')->where('id', afinaRowId('u1'))->value('body'))->toBeNull()
        ->and(DB::table('afina_webhook_receipts')->where('id', afinaRowId('u2'))->value('body'))->toContain('Other Person')
        ->and(DB::table('afina_erasure_review')->where('row_id', afinaRowId('u1'))->value('decided_by'))->toBe('mcp:5')
        ->and($left['rows'])->toBe([])
        ->and(collect(afinaMcpLog()->records)->last()['context'])->toMatchArray(['tool' => 'afina.subject.review', 'erasure' => $erasure])
        ->and(collect(afinaMcpLog()->records)->firstWhere('context.tool', 'afina.subject.review.erase')['context'])->toMatchArray(['decision' => 'erase', 'id' => afinaRowId('u1')])
        ->and(Tools\SubjectReviewEraseTool::reversible())->toBeFalse()
        ->and(new Tools\SubjectReviewEraseTool())->toBeInstanceOf(\EvolutionCMS\eMCP\Contracts\DestructiveSite::class)
        ->and(new Tools\SubjectReviewKeepTool())->not->toBeInstanceOf(\EvolutionCMS\eMCP\Contracts\DestructiveSite::class);
});

it('gives no version for a review row cut over MCP and refuses its erase there; the console shows it whole and decides it', function () {
    $this->app['config']->set(Operations::SUBJECT_SETTING, true);
    $note = str_repeat('word ', 5000) . 'Hidden Tail Person';
    afinaQa23McpReceipt(afinaRowId('u1'), json_encode(['buyer' => '42', 'note' => $note]));
    $erasure = afinaMcpCall(Tools\SubjectEraseTool::class, $this->subject + ['reason' => 'request', 'confirm' => true])['data']['erasure']['erasure_id'];
    $row = ['erasure' => $erasure, 'location' => 'webhook_receipts', 'id' => afinaRowId('u1')];

    $read = afinaMcpCall(Tools\SubjectReviewRowTool::class, $row + ['reason' => 'request'])['data'];
    $data = new \Elcreator\aFina\Privacy\SubjectData();
    $version = $data->reviewRow($erasure, 'webhook_receipts', afinaRowId('u1'))['version'];
    $erase = afinaMcpCall(Tools\SubjectReviewEraseTool::class, $row + ['version' => $version, 'reason' => 'the buyer is the subject', 'confirm' => true])['data'];

    $output = new \Symfony\Component\Console\Output\BufferedOutput();
    $command = new \Elcreator\aFina\Console\SubjectReviewCommand();
    $input = new \Symfony\Component\Console\Input\ArrayInput(['--erasure' => $erasure, '--location' => 'webhook_receipts', '--show' => afinaRowId('u1')], $command->getDefinition());
    $command->setInput($input);
    $command->setOutput(new \Illuminate\Console\OutputStyle($input, $output));
    $command->handle($data);
    $shown = json_decode($output->fetch(), true);
    $data->decide($erasure, 'webhook_receipts', afinaRowId('u1'), 'erase', 'dpo', 'the buyer is the subject', $shown['version']);

    expect($read['row']['truncated'])->toBeTrue()
        ->and($read['row'])->not->toHaveKey('version')
        ->and($read['hint'])->toContain('afina:subject:review --show')
        ->and(json_encode($read))->not->toContain('Hidden Tail Person')
        ->and($erase['error'])->toBe('refused')
        ->and($erase['message'] ?? json_encode($erase))->toContain('afina:subject:review --show')
        ->and($shown['content']['body']['note'])->toBe($note)
        ->and(DB::table('afina_webhook_receipts')->where('id', afinaRowId('u1'))->value('body'))->toBeNull();
});

it('marks a review row shown whole over MCP as not truncated, with its version', function () {
    $this->app['config']->set(Operations::SUBJECT_SETTING, true);
    afinaQa23McpReceipt(afinaRowId('u1'), '{"buyer":"42","name":"Secret Person"}');
    $erasure = afinaMcpCall(Tools\SubjectEraseTool::class, $this->subject + ['reason' => 'request', 'confirm' => true])['data']['erasure']['erasure_id'];

    $read = afinaMcpCall(Tools\SubjectReviewRowTool::class, ['erasure' => $erasure, 'location' => 'webhook_receipts', 'id' => afinaRowId('u1'), 'reason' => 'request'])['data'];

    expect($read['row']['truncated'])->toBeFalse()
        ->and($read['row']['version'])->toMatch('/^[0-9a-f]{64}$/');
});

it('gives no version for a review row with masked values over MCP and refuses its erase there; a plain row keeps its version', function () {
    $this->app['config']->set(Operations::SUBJECT_SETTING, true);
    afinaQa23McpReceipt(afinaRowId('u1'), json_encode(['buyer' => '42', 'author' => 'Hidden Author Person']));
    afinaQa23McpReceipt(afinaRowId('u2'), json_encode(['buyer' => '42', 'ref' => str_repeat('Ab3', 15)]));
    afinaQa23McpReceipt(afinaRowId('u3'), json_encode(['buyer' => '42', 'name' => "Plain\n  Person"]));
    $erasure = afinaMcpCall(Tools\SubjectEraseTool::class, $this->subject + ['reason' => 'request', 'confirm' => true])['data']['erasure']['erasure_id'];
    $row = fn (string $id) => ['erasure' => $erasure, 'location' => 'webhook_receipts', 'id' => $id];
    $data = new \Elcreator\aFina\Privacy\SubjectData();
    $erase = fn (string $id) => afinaMcpCall(Tools\SubjectReviewEraseTool::class, $row($id) + ['version' => $data->reviewRow($erasure, 'webhook_receipts', $id)['version'],
        'reason' => 'the buyer is the subject', 'confirm' => true])['data'];

    $author = afinaMcpCall(Tools\SubjectReviewRowTool::class, $row(afinaRowId('u1')) + ['reason' => 'request'])['data'];
    $token = afinaMcpCall(Tools\SubjectReviewRowTool::class, $row(afinaRowId('u2')) + ['reason' => 'request'])['data'];
    $plain = afinaMcpCall(Tools\SubjectReviewRowTool::class, $row(afinaRowId('u3')) + ['reason' => 'request'])['data'];
    $erasedAuthor = $erase(afinaRowId('u1'));
    $erasedToken = $erase(afinaRowId('u2'));
    $erasedPlain = $erase(afinaRowId('u3'));

    expect($author['row'])->toMatchArray(['truncated' => false, 'masked' => true])->not->toHaveKey('version')
        ->and($author['hint'])->toContain('afina:subject:review --show')
        ->and(json_encode($author))->not->toContain('Hidden Author Person')
        ->and($token['row'])->toMatchArray(['truncated' => false, 'masked' => true])->not->toHaveKey('version')
        ->and($plain['row'])->toMatchArray(['truncated' => false, 'masked' => false])
        ->and($plain['row']['version'])->toMatch('/^[0-9a-f]{64}$/')
        ->and($erasedAuthor['error'])->toBe('refused')
        ->and($erasedToken['error'])->toBe('refused')
        ->and($erasedPlain['decision'])->toMatchArray(['id' => afinaRowId('u3'), 'decision' => 'erase'])
        ->and(DB::table('afina_webhook_receipts')->where('id', afinaRowId('u1'))->value('body'))->toContain('Hidden Author Person')
        ->and(DB::table('afina_webhook_receipts')->where('id', afinaRowId('u2'))->value('body'))->not->toBeNull()
        ->and(DB::table('afina_webhook_receipts')->where('id', afinaRowId('u3'))->value('body'))->toBeNull();
});

it('names the Evolution CMS user an email belongs to, as the console does', function () {
    $this->app['config']->set(Operations::SUBJECT_SETTING, true);
    Illuminate\Support\Facades\Schema::create('user_attributes', function (Illuminate\Database\Schema\Blueprint $t) {
        $t->increments('id');
        $t->unsignedInteger('internalKey')->default(0);
        $t->string('email')->default('');
    });
    DB::table('user_attributes')->insert([['internalKey' => 7, 'email' => 'other@example.com'], ['internalKey' => 42, 'email' => 'Ann@Example.com']]);
    afinaMcpEvent('42', 'CustomerUpdated', 'evo_user');

    $byEmail = afinaMcpCall(Tools\SubjectFindTool::class, ['email' => 'ANN@example.com'])['data'];
    $named = afinaMcpCall(Tools\SubjectFindTool::class, ['local' => ['evo_user:42'], 'external' => ['ANN@example.com']])['data'];
    $exported = afinaMcpCall(Tools\SubjectExportTool::class, ['email' => 'ann@example.com', 'reason' => 'request'])['data'];
    $user = afinaMcpCall(Tools\SubjectFindTool::class, ['email' => 'ann@example.com', 'local' => ['evo_user:7']])['data'];
    $bad = afinaMcpCall(Tools\SubjectFindTool::class, ['email' => 'not-an-email'])['data'];
    $none = afinaMcpCall(Tools\SubjectFindTool::class, ['email' => 'nobody@example.com'])['data'];

    expect($none['evo_users_by_email'])->toBe([])
        ->and($byEmail['evo_users_by_email'])->toBe(['42'])
        ->and($byEmail['locations']['events'])->toBe(1)
        ->and($byEmail['subject'])->toBe($named['subject'])
        ->and($named)->not->toHaveKey('evo_users_by_email')
        ->and($exported['evo_users_by_email'])->toBe(['42'])
        ->and($exported['export']['locations']['events'])->toHaveCount(1)
        ->and($user)->not->toHaveKey('evo_users_by_email')
        ->and($user['locations']['events'])->toBe(0)
        ->and($bad['error'])->toBe('invalid')
        ->and(json_encode(afinaMcpLog()->records))->not->toContain('example.com');

    // The tools never ask other packages, so two users sharing the email are both named, as two evo_user locals are.
    DB::table('user_attributes')->insert(['internalKey' => 43, 'email' => 'ann@example.com']);

    expect(afinaMcpCall(Tools\SubjectFindTool::class, ['email' => 'ann@example.com'])['data']['evo_users_by_email'])->toBe(['42', '43']);
});

it('refuses to erase for an email several Evolution CMS users share, and any request past the lookup limit', function () {
    $this->app['config']->set(Operations::SUBJECT_SETTING, true);
    Illuminate\Support\Facades\Schema::create('user_attributes', function (Illuminate\Database\Schema\Blueprint $t) {
        $t->increments('id');
        $t->unsignedInteger('internalKey')->default(0);
        $t->string('email')->default('');
    });
    DB::table('user_attributes')->insert([['internalKey' => 42, 'email' => 'ann@example.com'], ['internalKey' => 43, 'email' => 'ANN@example.com']]);
    afinaMcpEvent('42', 'CustomerUpdated', 'evo_user');
    $erase = ['email' => 'ann@example.com', 'reason' => 'request', 'confirm' => true];

    $shared = afinaMcpCall(Tools\SubjectEraseTool::class, $erase)['data'];
    $found = afinaMcpCall(Tools\SubjectFindTool::class, ['email' => 'ann@example.com'])['data'];
    $erasuresAfterRefusal = DB::table('afina_erasures')->count();
    $named = afinaMcpCall(Tools\SubjectEraseTool::class, $erase + ['local' => ['evo_user:42']])['data'];

    expect($shared['error'])->toBe('refused')
        ->and($shared['message'])->toContain('42, 43')->toContain('evo_user')
        ->and($found['evo_users_by_email'])->toBe(['42', '43'])
        ->and($erasuresAfterRefusal)->toBe(0)
        ->and($named)->not->toHaveKey('error')
        ->and($named)->not->toHaveKey('evo_users_by_email');

    DB::table('user_attributes')->insert(array_map(static fn (int $id) => ['internalKey' => $id, 'email' => 'ann@example.com'], range(100, 100 + CmsUsers::LIMIT)));

    $over = afinaMcpCall(Tools\SubjectFindTool::class, ['email' => 'ann@example.com'])['data'];

    expect($over['error'])->toBe('refused')
        ->and($over['message'])->toContain('More than ' . CmsUsers::LIMIT . ' Evolution CMS users have this email')
        ->and(json_encode(afinaMcpLog()->records))->not->toContain('example.com');
});
