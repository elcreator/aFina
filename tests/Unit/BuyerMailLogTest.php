<?php

require_once __DIR__ . '/../documents.php';
require_once __DIR__ . '/../issuers.php';
require_once __DIR__ . '/../settings.php';
require_once __DIR__ . '/../buyermail.php';

use Carbon\Carbon;
use Elcreator\aFina\Admin\BuyerMailLog;
use Elcreator\aFina\BuyerMail\BuyerMail;
use Elcreator\aFina\BuyerMail\BuyerMailException;
use Elcreator\aFina\BuyerMail\BuyerMailReviews;
use Elcreator\aFina\BuyerMail\BuyerMailRun;
use Elcreator\aFina\BuyerMail\BuyerMails;
use Elcreator\aFina\BuyerMail\BuyerMailSenders;
use Elcreator\aFina\BuyerMail\BuyerMailSetting;
use Elcreator\aFina\BuyerMail\MailClaim;
use Elcreator\aFina\BuyerMail\MailOutcome;
use Elcreator\aFina\BuyerMail\MailTemplateSetting;
use Elcreator\aFina\BuyerMail\SendsBuyerMail;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Documents\DocumentFile;
use Elcreator\aFina\Documents\DocumentObservation;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Documents\ObservedBy;
use Elcreator\aFina\Mcp\Tools;
use Elcreator\aFina\Privacy\SubjectData;
use Elcreator\aFina\Privacy\SubjectSelector;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewSources;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFina\Settings\SettingKinds;
use Illuminate\Support\Facades\DB;

/** The log of e-mails to buyers, sending one again by a person, and the proposal of an agent. */

beforeEach(function () {
    $this->app = afinaDocumentsWire(afinaSettingsBoot());
    foreach (glob(afinaPath('database/migrations/*buyer_mail*')) as $file) {
        (require $file)->up();
    }
    afinaIssuers('fakturoid', 'zoho');
    $this->app->instance(BuyerMailSenders::class, $this->senders = new BuyerMailSenders());
    foreach ([BuyerMailSetting::class, MailTemplateSetting::class] as $class) {
        $this->app->make(SettingKinds::class)->add($this->app->make($class));
    }
    $this->app->instance(BuyerMails::class, $this->mails = afinaMailsOn());
    $this->app->instance(BuyerMailReviews::class, $this->reviews = new BuyerMailReviews($this->mails, $this->app->make('translator')));
    $this->app->instance(ReviewSources::class, $sources = new ReviewSources());
    $sources->add($this->reviews);
    $this->transport = new AfinaFakeMailTransport();
    $this->orders = new AfinaMailOrders();
    $this->orders->orders['42'] = afinaMailOrder();
    $this->run = fn () => (new BuyerMailRun($this->mails, $this->senders, $this->transport, afinaDocQueries(), afinaDocFiles(), fn () => $this->orders))->run();
    $this->document = function (mixed ...$with): string {
        static $n = 0;
        $n++;

        return afinaDocRegistry()->record(afinaDocInvoice(...$with + ['provider' => 'fakturoid', 'connectionId' => 'c1', 'externalId' => "f-{$n}", 'number' => "F/{$n}", 'format' => LegalDocument::PDF,
            'lifecycle' => DocumentStatus::ISSUED, 'files' => [afinaDocFiles()->put('%PDF-1.7 one', DocumentFile::ORIGINAL, 'application/pdf', 'x.pdf')]]))->document->id;
    };
    // One e-mail that ended as $outcome.
    $this->ended = function (?MailOutcome $outcome = null, ?string $document = null): BuyerMail {
        $mail = $this->mails->documentIssued($document ?? ($this->document)(), afinaMailOrder());
        $this->transport->outcomes = [$outcome ?? MailOutcome::sent()];
        ($this->run)();

        return $this->mails->find($mail->id);
    };
    $this->by = fn (string $sender) => afinaMailSettings(array_fill_keys(BuyerMail::PURPOSES, ['on' => true, 'sender' => $sender]));
    ($this->by)('afina');
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE, Permissions::DOCUMENTS]);
});

afterEach(function () {
    Carbon::setTestNow();
    unset($_SESSION['_token'], $_SESSION['mgrValidated']);
});

it('sends an e-mail again as a row of its own that names the first and the person', function (Closure $first) {
    $mail = $first->call($this);
    $before = count($this->transport->messages);
    $again = $this->mails->resend($mail->id, 'manager:7', 'Jana lost it');
    ($this->run)();
    $row = DB::table(BuyerMails::TABLE)->where('uuid', $again->id)->first();

    expect($again)->toMatchObject(['status' => BuyerMail::WAITING, 'resendOf' => $mail->id, 'occasion' => $mail->occasion, 'sender' => 'afina'])
        ->and($this->mails->find($again->id))->toMatchObject(['status' => BuyerMail::SENT, 'addressMasked' => 'J***@Example.test'])
        ->and($this->transport->messages)->toHaveCount($before + 1)
        ->and([$row->resend_by, $row->resend_reason])->toBe(['manager:7', 'Jana lost it'])
        // The first keeps how it ended.
        ->and($this->mails->find($mail->id))->toMatchObject(['status' => $mail->status, 'reason' => $mail->reason])
        ->and($this->reviews->openCount())->toBe(0)
        ->and(fn () => $this->mails->resend($mail->id, 'manager:7'))->toThrow(BuyerMailException::class, 'sent again already')
        ->and($this->mails->resend($again->id, 'manager:7')->resendOf)->toBe($again->id);
})->with([
    'sent' => [fn () => ($this->ended)()],
    'refused' => [fn () => ($this->ended)(MailOutcome::refused('MAILBOX_FULL'))],
    'unclear' => [fn () => ($this->ended)(MailOutcome::unknown('NO_ANSWER'))],
    'not sent, a person found out' => [function () {
        $mail = ($this->ended)(MailOutcome::unknown('NO_ANSWER'));
        $this->reviews->resolveWith($mail->id, 'not_sent', 'manager:7', 'asked');

        return $this->mails->find($mail->id);
    }],
    'history' => [fn () => $this->mails->documentIssued(($this->document)(), afinaMailOrder(), backfill: true)],
    'no address then' => [fn () => $this->mails->documentIssued(($this->document)(), afinaMailOrder('42', null))],
    'too late' => [function () {
        $mail = $this->mails->documentIssued(($this->document)(), afinaMailOrder());
        Carbon::setTestNow(Carbon::now()->addDays(4));

        return $this->mails->find($mail->id);
    }],
]);

it('does not send again what a person may not overrule', function (Closure $first, string $why) {
    $mail = $first->call($this);
    $rows = DB::table(BuyerMails::TABLE)->count();

    expect(fn () => $this->mails->resend($mail->id, 'manager:7'))->toThrow(BuyerMailException::class, $why)
        ->and(fn () => $this->mails->proposeResend($mail->id, 'mcp:7', 'x'))->toThrow(BuyerMailException::class, $why)
        ->and(DB::table(BuyerMails::TABLE)->count())->toBe($rows)->and($this->reviews->openCount())->toBe(0);
})->with([
    'still waiting' => [fn () => $this->mails->documentIssued(($this->document)(), afinaMailOrder()), 'still being sent'],
    'made by a person' => [fn () => $this->mails->documentIssued(($this->document)(), afinaMailOrder(), madeByPerson: true), 'for this reason'],
    'was off' => [function () {
        afinaMailSettings([]);
        $mail = $this->mails->documentIssued(($this->document)(), afinaMailOrder());
        ($this->by)('afina');

        return $mail;
    }, 'for this reason'],
    'is off now' => [function () {
        $mail = ($this->ended)();
        afinaMailSettings([]);

        return $mail;
    }, 'is off'],
    'the document was cancelled' => [function () {
        $id = ($this->document)();
        $mail = ($this->ended)(document: $id);
        DB::table('afina_documents')->where('uuid', $id)->update(['lifecycle' => DocumentStatus::CANCELLED]);

        return $mail;
    }, 'cancelled'],
    'an eFaktura order' => [fn () => ($this->ended)(MailOutcome::refused('X'), ($this->document)(provider: 'efaktura')), 'for this reason'],
    'sent, but eFaktura issues by now' => [function () {
        $id = ($this->document)();
        $mail = ($this->ended)(document: $id);
        DB::table('afina_documents')->where('uuid', $id)->update(['provider' => 'efaktura']);

        return $mail;
    }, 'delivers its documents itself'],
    'void in the service' => [function () {
        $id = ($this->document)();
        $mail = ($this->ended)(document: $id);
        afinaDocRegistry()->observe($id, DocumentObservation::voided(new ObservedBy('tests.poll', seenAt: '2027-01-15T09:00:00.000Z')));

        return $mail;
    }, 'cancelled'],
    'the service cannot be asked' => [function () {
        $mail = ($this->ended)();
        ($this->by)('service');

        return $mail;
    }, 'cannot be asked'],
    'the buyer was erased' => [function () {
        $mail = ($this->ended)(MailOutcome::refused('X'));
        (new SubjectData())->erase(new SubjectSelector([], ['jana@example.test']), 'dpo', 'request');

        return $mail;
    }, 'erased'],
]);

it('lets only a person send again, and once when two do at a time', function () {
    $mail = ($this->ended)();

    expect(fn () => $this->mails->resend($mail->id, 'mcp:7'))->toThrow(BuyerMailException::class, 'Only a person');

    // Another person was first, between the look and the write.
    $fired = false;
    DB::connection()->beforeExecuting(function (string $sql) use (&$fired, $mail) {
        if (!$fired && str_contains($sql, 'resent_ts') && str_starts_with(strtolower($sql), 'update')) {
            $fired = true;
            $this->mails->resend($mail->id, 'manager:8');
        }
    });

    expect(fn () => $this->mails->resend($mail->id, 'manager:7'))->toThrow(BuyerMailException::class)->and($fired)->toBeTrue()
        ->and(DB::table(BuyerMails::TABLE)->where('resend_of', $mail->id)->count())->toBeLessThanOrEqual(1);
});

it('keeps the first decision for packages, and the late proof for the first e-mail', function () {
    $id = ($this->document)();
    $mail = $this->mails->documentIssued($id, afinaMailOrder());
    $claim = $this->mails->claim($mail->id, BuyerMail::AFINA, afinaMailOrder());
    $this->mails->unknown($mail->id, $claim->token);
    $again = $this->mails->resend($mail->id, 'manager:7');

    expect($this->mails->documentIssued($id, afinaMailOrder(), paid: true)->id)->toBe($mail->id)
        ->and($this->mails->find($again->id)->paid)->toBeTrue()
        ->and($this->mails->sent($mail->id, $claim->token)->status)->toBe(BuyerMail::SENT)
        ->and($this->mails->find($again->id)->status)->toBe(BuyerMail::WAITING);
});

it('does not give the first e-mail back to its service once it was sent again', function () {
    ($this->by)('service');
    $id = ($this->document)();
    $mail = $this->mails->documentIssued($id, afinaMailOrder());
    expect($mail->reason)->toBe(BuyerMail::SERVICE_CANNOT);

    ($this->by)('afina');
    $this->mails->resend($mail->id, 'manager:7');
    ($this->by)('service');
    $this->senders->register($sender = new class implements SendsBuyerMail {
        public int $sent = 0;

        public function provider(): string
        {
            return 'fakturoid';
        }

        public function problem(string $environment, string $connectionId, string $purpose): ?string
        {
            return null;
        }

        public function send(MailClaim $claim, OrderSnapshot $order): MailOutcome
        {
            $this->sent++;

            return MailOutcome::sent();
        }
    });

    expect($this->mails->documentIssued($id, afinaMailOrder())->status)->toBe(BuyerMail::FAILED);
    ($this->run)();
    expect($this->transport->messages)->toHaveCount(1)->and($sender->sent)->toBe(0);

    // A service that can be asked is asked again.
    $newer = DB::table(BuyerMails::TABLE)->where('resend_of', $mail->id)->value('uuid');
    $this->mails->resend($newer, 'manager:7');
    ($this->run)();
    expect($sender->sent)->toBe(1);
});

it('shows a proposal of an agent in Reviews, where only a person decides', function () {
    $mail = ($this->ended)();
    $answer = afinaMcpCall(Tools\BuyerMailProposeTool::class, ['id' => $mail->id, 'reason' => 'the buyer wrote that nothing came']);
    $item = $this->reviews->find($mail->id);

    expect($answer['data'])->toBe(['id' => $mail->id, 'status' => 'proposed'])
        ->and($this->transport->messages)->toHaveCount(1)
        ->and($item->code)->toBe(BuyerMailReviews::PROPOSED)->and($item->written)->toBe(['proposal_reason'])
        ->and($item->details)->toMatchArray(['proposed_by' => 'mcp:' . AFINA_MCP_MANAGER, 'proposal_reason' => 'the buyer wrote that nothing came', 'status' => 'sent'])
        ->and(array_map(static fn ($a) => [$a->key, $a->peopleOnly], $item->actions))->toBe([['send_again', true], ['decline', true]])
        ->and($this->reviews->open(1, ['code' => BuyerMailReviews::CODE]))->toBe([])->and($this->reviews->open(1, ['code' => BuyerMailReviews::PROPOSED]))->toHaveCount(1)
        ->and($this->reviews->openCount(Carbon::now()->subMinute()))->toBe(1)->and($this->reviews->openCount(Carbon::now()->addMinute()))->toBe(0);

    $act = afinaMcpCall(Tools\ReviewActTool::class, ['source' => 'buyer_mail', 'id' => $mail->id, 'action' => 'send_again', 'confirm' => true]);
    expect($act['ok'])->toBeFalse()->and($act['data']['message'])->toContain('Only a person')->and($this->reviews->openCount())->toBe(1);

    $this->reviews->resolveWith($mail->id, 'send_again', 'manager:7', 'asked her');
    ($this->run)();
    expect($this->transport->messages)->toHaveCount(2)->and($this->reviews->openCount())->toBe(0);
});

it('does not take an invoice sent again for another one that is not decided yet', function () {
    $first = ($this->ended)();
    // Nothing of the order is sent any more but a second invoice, which its package has not asked about yet.
    $again = $this->mails->resend($first->id, 'manager:7');
    DB::table(BuyerMails::TABLE)->whereIn('uuid', [$first->id, $again->id])->update(['status' => BuyerMail::FAILED, 'reason' => BuyerMail::REFUSED]);
    ($this->document)();

    expect($this->mails->paymentCaptured('pay_1', afinaMailOrder(), 'fakturoid', 'c1', Carbon::now(), invoiceFollows: false)->reason)->toBe(BuyerMail::INVOICE_COVERS);
});

it('keeps a proposal that replaced the one a person was deciding', function (string $action, bool $unclear) {
    $mail = ($this->ended)(...($unclear ? [MailOutcome::unknown('NO_ANSWER')] : []));
    $this->mails->proposeResend($mail->id, 'mcp:7', 'first');
    // The agent writes between the read and the update of the decision.
    $seen = false;
    DB::listen(function ($query) use ($mail, &$seen) {
        if (!$seen && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'proposed_ts') && in_array($mail->id, $query->bindings, true)) {
            $seen = true;
            $this->mails->proposeResend($mail->id, 'mcp:8', 'second');
        }
    });

    expect(fn () => $this->reviews->resolveWith($mail->id, $action, 'manager:7', 'no'))->toThrow(ReviewException::class, 'changed meanwhile')
        ->and($seen)->toBeTrue()->and($this->reviews->find($mail->id)->details['proposal_reason'])->toBe('second');

    $this->reviews->resolveWith($mail->id, $action, 'manager:7', 'no');
    expect($this->reviews->openCount())->toBe(0);
})->with(['declined' => ['decline', false], 'was sent' => ['was_sent', true]]);

it('sends nothing when a person declines, and closes a proposal that is settled otherwise', function () {
    $mail = ($this->ended)();
    $this->mails->proposeResend($mail->id, 'mcp:7', 'x');
    $this->reviews->resolveWith($mail->id, 'decline', 'manager:7', 'she has it');

    expect($this->reviews->openCount())->toBe(0)->and($this->mails->find($mail->id)->status)->toBe(BuyerMail::SENT)
        ->and(fn () => $this->reviews->resolveWith($mail->id, 'send_again', 'manager:7', ''))->toThrow(ReviewException::class);

    // One question for an unclear e-mail, also with a proposal.
    $unclear = ($this->ended)(MailOutcome::unknown('NO_ANSWER'));
    $this->mails->proposeResend($unclear->id, 'mcp:7', 'x');
    expect($this->reviews->openCount())->toBe(1)->and($this->reviews->find($unclear->id)->code)->toBe(BuyerMailReviews::CODE)
        ->and(fn () => $this->reviews->resolveWith($unclear->id, 'decline', 'manager:7', ''))->toThrow(ReviewException::class);
    $this->reviews->resolveWith($unclear->id, 'was_sent', 'manager:7', 'in the log');
    expect($this->reviews->openCount())->toBe(0);
});

it('shows the log to people and agents without the address, a text or a link', function () {
    $mail = ($this->ended)();
    $thanks = $this->mails->paymentCaptured('pay-1', afinaMailOrder(), 'fakturoid', 'c1', Carbon::now(), invoiceFollows: true);
    $skipped = $this->mails->documentIssued(($this->document)(), afinaMailOrder(), backfill: true);
    $all = afinaMcpCall(Tools\BuyerMailsTool::class);

    expect(array_column($all['data']['emails'], 'id'))->toBe([$skipped->id, $thanks->id, $mail->id])
        ->and($all['data']['emails'][2])->toMatchArray(['order' => '42', 'purpose' => 'invoice', 'sender' => 'afina', 'to' => 'J***@Example.test', 'status' => 'sent', 'reason' => null, 'can_send_again' => true])
        ->and($all['data']['emails'][2]['zone'])->not->toBeNull()
        ->and($all['data']['emails'][1])->toMatchArray(['document' => null, 'payment' => 'pay-1', 'reason' => 'invoice_covers', 'can_send_again' => false])
        ->and($all['json'])->not->toContain('Jana@')->not->toContain('token');

    $number = $all['data']['emails'][2]['document']['number'];
    foreach ([['document' => $number], ['document' => $mail->occasion], ['status' => 'sent'], ['purpose' => 'invoice', 'limit' => 1, 'page' => 2]] as $filter) {
        expect(array_column(afinaMcpCall(Tools\BuyerMailsTool::class, $filter)['data']['emails'], 'id'))->toBe([$mail->id]);
    }
    expect(afinaMcpCall(Tools\BuyerMailsTool::class, ['order' => '43'])['data']['total'])->toBe(0)
        ->and(afinaMcpCall(Tools\BuyerMailsTool::class, ['status' => 'lost'])['ok'])->toBeFalse();

    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW]);
    expect(afinaMcpCall(Tools\BuyerMailsTool::class)['ok'])->toBeTrue()
        ->and(afinaMcpCall(Tools\BuyerMailProposeTool::class, ['id' => $mail->id, 'reason' => 'x'])['ok'])->toBeFalse();
});

it('sends again and closes a review from the E-mail tab', function () {
    $sent = ($this->ended)();
    $unclear = ($this->ended)(MailOutcome::unknown('NO_ANSWER'));
    $html = (string) afinaManagerGet(['tab' => 'email'])->getContent();

    expect($html)->toContain('gets it a second time')->toContain('may already have this e-mail')->toContain('J***@Example.test')->toContain('The answer was lost')
        ->not->toContain('aFina::')->not->toContain('ui_mail_');

    $refused = afinaManagerPost('emailResend', ['mail' => $sent->id, 'reason' => 'lost']);
    expect($refused->getStatusCode())->not->toBe(303)->and(DB::table(BuyerMails::TABLE)->count())->toBe(2);

    $done = afinaManagerPost('emailResend', ['mail' => $sent->id, 'reason' => 'lost', 'confirm' => '1', 'return' => 'log_order=42']);
    expect($done->headers->get('Location'))->toContain('notice=buyer_mail_resent')->toContain('log_order=42')->toEndWith('#af-mail-log')
        ->and(DB::table(BuyerMails::TABLE)->where('resend_of', $sent->id)->value('resend_by'))->toBe('manager:' . AFINA_MCP_MANAGER);

    $closed = afinaManagerPost('emailWasSent', ['mail' => $unclear->id, 'reason' => 'in the server log', 'confirm' => '1']);
    expect($closed->headers->get('Location'))->toContain('notice=buyer_mail_was_sent')->and($this->mails->find($unclear->id)->status)->toBe(BuyerMail::SENT)
        ->and($this->reviews->openCount())->toBe(0);

    $html = (string) afinaManagerGet(['tab' => 'email', 'log_status' => 'waiting', 'notice' => 'buyer_mail_resent'])->getContent();
    expect($html)->toContain('Sent again by manager:')->toContain('Found: 1')->not->toContain('notice_buyer');
    expect((string) afinaManagerGet(['tab' => 'email', 'log_status' => 'nonsense'])->getContent())->toContain('af-error')->toContain('name="on_invoice"');
    expect((string) afinaManagerGet(['tab' => 'documents'])->getContent())->toContain('Open in the log')->toContain('log_document=' . $sent->occasion);

    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW]);
    expect((string) afinaManagerGet(['tab' => 'email'])->getContent())->toContain('J***@Example.test')->not->toContain('email/resend')->not->toContain('email/was-sent');
});

it('never sends again for an agent, whatever way it asks', function () {
    $mail = ($this->ended)();

    expect(fn () => Elcreator\aFina\Mcp\AfinaTool::operations()->buyerMailLog()->resend(['mail' => $mail->id, 'reason' => 'x', 'confirm' => true]))
        ->toThrow(Elcreator\aFina\Admin\AdminFailure::class, 'Only a person');
});

it('refuses an agent a plan for the settings and texts of buyer e-mails, and shows it the preview', function (string $kind, string $id, string $environment, mixed $value) {
    $settings = [['kind' => $kind, 'id' => $id, 'environment' => $environment, 'value' => $value]];
    $day = ['effective_on' => '2027-02-01', 'time_zone' => 'Europe/Bratislava'];
    $preview = afinaMcpCall(Tools\SettingPreviewTool::class, ['settings' => $settings] + $day);
    $plan = afinaMcpCall(Tools\SettingPlanTool::class, ['settings' => $settings, 'token' => $preview['data']['token'] ?? '', 'confirm' => true] + $day);

    expect($preview['ok'])->toBeTrue()->and($plan['ok'])->toBeFalse()->and($plan['data']['message'])->toContain('Only a person')
        ->and(DB::table('afina_setting_changes')->where('status', 'scheduled')->count())->toBe(0);
})->with([
    'who e-mails what' => ['buyer_mail', 'purposes', 'live', ['invoice' => ['on' => true, 'sender' => 'afina']]],
    'a text' => ['buyer_mail_template', 'invoice.en', '', ['subject' => 'Hi', 'body' => '<p>Hi</p>']],
]);

it('exports what people and agents wrote, and erases it with the subject', function () {
    $mail = ($this->ended)();
    $again = $this->mails->resend($mail->id, 'manager:7', 'Jana lost it');
    $other = ($this->ended)();
    $this->mails->proposeResend($other->id, 'mcp:7', 'Jana wrote');
    $data = new SubjectData();
    $subject = new SubjectSelector([['type' => 'order', 'id' => '42']]);
    $found = json_encode($data->export($subject)['locations']['buyer_mails']);

    expect($found)->toContain('Jana lost it')->toContain('Jana wrote')->not->toContain('address_hash');
    $data->erase($subject, 'dpo', 'request');

    expect(json_encode(DB::table(BuyerMails::TABLE)->get()))->not->toContain('Jana')->not->toContain('J***')
        ->and($this->reviews->openCount())->toBe(0)->and($this->mails->find($again->id))->toMatchObject(['reason' => BuyerMail::SENT === $this->mails->find($again->id)->status ? null : BuyerMail::ERASED]);
});

it('exports and erases by the address also what was sent again and still waits', function () {
    $mail = ($this->ended)();
    $again = $this->mails->resend($mail->id, 'manager:7', 'Jana lost it');
    $data = new SubjectData();
    $subject = new SubjectSelector([], ['jana@example.test']);

    expect(array_column($data->export($subject)['locations']['buyer_mails'], 'uuid'))->toBe([$mail->id, $again->id]);
    expect($data->erase($subject, 'dpo', 'request')['summary']['buyer_mails'])->toBe(2)
        ->and($this->mails->find($again->id)->reason)->toBe(BuyerMail::ERASED);
});

it('takes no proposal for an e-mail that waits again since it was looked at', function () {
    $mail = ($this->ended)(MailOutcome::refused('MAILBOX_FULL'));
    $armed = true;
    DB::connection()->beforeExecuting(function (string $sql) use (&$armed, $mail) {
        if ($armed && str_starts_with(strtolower($sql), 'update') && str_contains($sql, 'proposed_ts')) {
            $armed = false;
            DB::table(BuyerMails::TABLE)->where('uuid', $mail->id)->update(['status' => BuyerMail::WAITING, 'reason' => null]);
        }
    });

    expect(fn () => $this->mails->proposeResend($mail->id, 'mcp:7', 'x'))->toThrow(BuyerMailException::class, 'changed meanwhile')
        ->and($armed)->toBeFalse()->and($this->reviews->openCount())->toBe(0);
});

it('has words for every status and reason', function () {
    $words = require afinaPath('lang/en/global.php');
    $not = ['LIVE', 'PURPOSES', 'AFINA', 'SERVICE', 'INVOICE', 'PROFORMA', 'CORRECTION', 'PAYMENT_THANKS', 'WAITING', 'SENDING', 'SENT', 'SKIPPED', 'FAILED', 'UNCONFIRMED', 'NOT_MAILED_KIND', 'NOT_ISSUED', 'NOT_READY'];

    foreach (array_diff_key((new ReflectionClass(BuyerMail::class))->getConstants(), array_flip($not)) as $reason) {
        expect($words)->toHaveKey('ui_mail_reason_' . $reason);
    }
    foreach (BuyerMailLog::STATUSES as $status) {
        expect($words)->toHaveKeys(['ui_mail_status_' . $status, BuyerMailReviews::warning($status)]);
    }
});

it('continues an update that stopped halfway, and lets each e-mail in once', function () {
    $mail = ($this->ended)();
    $migration = require afinaPath('database/migrations/2027_01_30_000001_add_resend_to_afina_buyer_mails.php');
    Illuminate\Support\Facades\Schema::table(BuyerMails::TABLE, static fn ($t) => $t->dropColumn(['resent_ts', 'ordered_ts']));
    expect($this->mails->installed())->toBeFalse();
    $migration->up();
    expect($this->mails->installed())->toBeFalse();
    (require afinaPath('database/migrations/2027_02_02_000001_add_order_time_to_afina_erasures_and_buyer_mails.php'))->up();
    expect($this->mails->installed())->toBeTrue();
    $migration->up();
    $migration->down();
    $row = (array) DB::table(BuyerMails::TABLE)->where('uuid', $mail->id)->first();
    unset($row['id'], $row['resend_of']);

    expect($this->mails->installed())->toBeTrue()
        ->and(DB::table(BuyerMails::TABLE)->insertOrIgnore(['uuid' => (string) Illuminate\Support\Str::uuid()] + $row))->toBe(0)
        ->and(Illuminate\Support\Facades\Schema::hasIndex(BuyerMails::TABLE, 'afina_buyer_mails_once'))->toBeFalse();
});

it('says why an e-mail about a cancelled order waits, also when it waits for the payment', function (bool $awaits) {
    $this->mails->documentIssued(($this->document)(), afinaMailOrder(), awaitsPayment: $awaits);
    Carbon::setTestNow(Carbon::now()->addMinutes(61));
    $this->orders->orders['42'] = afinaMailOrder(more: ['status' => 9]);
    ($this->run)();
    $shown = afinaMcpCall(Tools\BuyerMailsTool::class, ['status' => 'waiting'])['data']['emails'][0];

    expect($shown)->toMatchArray(['status' => 'waiting', 'reason' => 'order_cancelled', 'error_code' => null, 'can_send_again' => false])
        ->and($shown['reason_text'])->toContain('cancelled or deleted');
})->with([false, true]);

it('warns a person that a buyer has an e-mail that was sent elsewhere', function () {
    expect(BuyerMailReviews::warning(BuyerMail::SKIPPED, BuyerMail::SENT_ELSEWHERE))->toBe('ui_mail_again_sent')
        ->and(BuyerMailReviews::warning(BuyerMail::SKIPPED, BuyerMail::HISTORY))->toBe('ui_mail_again_first');
});
