<?php

require_once __DIR__ . '/../mcp.php';

use Carbon\Carbon;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Mcp\ToolProvider;
use Elcreator\aFina\Mcp\Tools;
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
    foreach ([Tools\SubjectFindTool::class, Tools\SubjectExportTool::class, Tools\SubjectEraseTool::class] as $class) {
        $answer = afinaMcpCall($class, $this->subject + ['reason' => 'request', 'confirm' => true]);

        expect($answer['data'])->toMatchArray(['error' => 'refused'])
            ->and($answer['data']['message'])->toContain(Operations::SUBJECT_SETTING)
            ->and((new $class())->shouldRegister())->toBeFalse()
            ->and((new ToolProvider())->tools())->not->toContain($class);
    }

    expect(DB::table('afina_events')->where('event_id', $this->event)->value('payload'))->toContain(AFINA_MCP_MARKER)
        ->and(collect(afinaMcpLog()->records)->pluck('context.outcome')->all())->toBe(['refused', 'refused', 'refused']);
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
    DB::table('afina_webhook_receipts')->insert(['id' => 'u1', 'connection_id' => 'c1', 'provider' => 'stripe', 'dedup_key' => 'evt_u1', 'body_hash' => 'sha256:aa',
        'body_size' => 30, 'body' => '{"buyer":"42","name":"Secret Person"}', 'state' => 'processed', 'received_at' => Carbon::now()]);
    $row = [['id' => 'u1', 'reason' => 'bare_local_id']];

    $found = afinaMcpCall(Tools\SubjectFindTool::class, $this->subject)['data'];
    $exported = afinaMcpCall(Tools\SubjectExportTool::class, $this->subject + ['reason' => 'request'])['data'];
    $erased = afinaMcpCall(Tools\SubjectEraseTool::class, $this->subject + ['reason' => 'request', 'confirm' => true])['data'];

    expect($found['needs_review']['webhook_receipts']['rows'])->toBe($row)
        ->and(json_encode($found['needs_review']))->not->toContain('Secret Person')
        ->and($exported['export']['needs_review']['webhook_receipts']['rows'])->toBe($row)
        ->and($erased['erasure']['needs_review']['webhook_receipts']['rows'])->toBe($row);
});
