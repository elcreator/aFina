<?php

require_once __DIR__ . '/../manager.php';

use Carbon\Carbon;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Mcp\Tools\ReviewActTool;
use Elcreator\aFina\Mcp\Tools\ReviewsTool;
use Elcreator\aFina\Review\ResolvesWithAction;
use Elcreator\aFina\Review\ResolvesWithActionInputs;
use Elcreator\aFina\Review\ReviewAction;
use Elcreator\aFina\Review\ReviewActionInput;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem;
use Elcreator\aFina\Review\ReviewSources;
use Elcreator\aFina\Security\Permissions;

function afinaInputItems(): array
{
    return [
        new ReviewAction('alternative', 'pkg::global.alt', '', false, [
            new ReviewActionInput('channel', 'enum', 'Channel', true, ['email', 'post'], 'Pick one'),
            ['key' => 'agreed_on', 'type' => 'date', 'label' => 'Agreed on', 'required' => true],
            ['key' => 'note', 'label' => 'Note', 'max_length' => 10],
            new ReviewActionInput('consent', 'bool', 'Consent given'),
        ]),
        new ReviewAction('plain', 'Plain'),
    ];
}

/** Runs actions without fields through resolveWith() and those with fields through resolveWithInputs(). */
final class InputsReviewSource implements ResolvesWithActionInputs
{
    public array $calls = [];
    public bool $open = true;
    public ?array $actions = null;

    public function key(): string
    {
        return 'inputs';
    }

    public function label(): string
    {
        return 'Inputs';
    }

    public function openCount(?DateTimeInterface $since = null): int
    {
        return (int) $this->open;
    }

    public function open(int $page, array $filters = []): array
    {
        return $page === 1 && $this->open ? [$this->find('1')] : [];
    }

    public function find(string $id): ?ReviewItem
    {
        return $this->open ? new ReviewItem($id, 'PEPPOL_NO_RECIPIENT', 'doc:1', Carbon::parse('2026-12-01'), 'No recipient', '', [], $this->actions ?? afinaInputItems()) : null;
    }

    public function resolve(string $id, string $actor, string $reason): void {}

    public function dismiss(string $id, string $actor, string $reason): void {}

    public function resolveWith(string $id, string $action, string $actor, string $reason): void
    {
        $this->calls[] = ['plain', $id, $action, $reason];
    }

    public function resolveWithInputs(string $id, string $action, string $actor, string $reason, array $inputs): void
    {
        if (($inputs['note'] ?? '') === 'refuse') {
            throw new ReviewException('Channel not allowed.');
        }

        $this->calls[] = ['inputs', $id, $action, $reason, $inputs];
    }
}

/** Has the actions with fields but cannot take them. */
final class NoInputsReviewSource implements ResolvesWithAction
{
    public function key(): string
    {
        return 'noinputs';
    }

    public function label(): string
    {
        return 'No inputs';
    }

    public function openCount(?DateTimeInterface $since = null): int
    {
        return 1;
    }

    public function open(int $page, array $filters = []): array
    {
        return $page === 1 ? [$this->find('1')] : [];
    }

    public function find(string $id): ?ReviewItem
    {
        return new ReviewItem($id, 'X', 'doc:1', Carbon::parse('2026-12-01'), 'T', '', [], afinaInputItems());
    }

    public function resolve(string $id, string $actor, string $reason): void {}

    public function dismiss(string $id, string $actor, string $reason): void {}

    public function resolveWith(string $id, string $action, string $actor, string $reason): void
    {
        throw new LogicException('must not be called');
    }
}

beforeEach(function () {
    $this->app = afinaManagerBoot();
    $this->app->singleton(ReviewSources::class);
    $this->source = new InputsReviewSource();
    $this->app->make(ReviewSources::class)->add($this->source);
    $this->app->make(ReviewSources::class)->add(new NoInputsReviewSource());
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);
    $this->base = ['source' => 'inputs', 'id' => '1', 'action' => 'alternative', 'reason' => 'Agreed', 'confirm' => '1'];
    $this->good = ['channel' => 'post', 'agreed_on' => '2026-12-10'];
});

afterEach(function () {
    unset($_SESSION['_token'], $_SESSION['mgrValidated']);
});

function afinaInputFailure(callable $call): ?AdminFailure
{
    try {
        $call();
    } catch (AdminFailure $e) {
        return $e;
    }

    return null;
}

it('declares inputs on an action and keeps the old shape without them', function () {
    [$alt, $plain] = afinaInputItems();

    expect($plain->toArray())->not->toHaveKey('inputs')
        ->and($alt->toArray()['inputs'][0])->toBe(['key' => 'channel', 'type' => 'enum', 'label' => 'Channel', 'required' => true, 'options' => ['email', 'post'], 'help' => 'Pick one', 'max_length' => 200])
        ->and($alt->input('note')?->maxLength)->toBe(10)
        ->and(ReviewAction::from(['key' => 'a', 'label' => 'A', 'inputs' => [['key' => 'd', 'type' => 'date', 'label' => 'D']]])->inputs[0]->type)->toBe('date')
        ->and(fn () => new ReviewAction('a', 'A', '', false, array_map(fn ($i) => ['key' => "k$i", 'label' => 'L'], range(1, 9))))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ReviewAction('a', 'A', '', false, [['key' => 'k', 'label' => 'L'], ['key' => 'k', 'label' => 'M']]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ReviewActionInput('k', 'file', 'L'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ReviewActionInput('k', 'enum', 'L'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ReviewActionInput('k', 'text', 'L', false, ['x']))->toThrow(InvalidArgumentException::class);
});

it('validates the shape of each field type', function () {
    $date = new ReviewActionInput('d', 'date', 'D');
    $text = new ReviewActionInput('t', 'text', 'T', false, [], '', 5);

    expect($date->validate('2024-02-29'))->toBe('2024-02-29')
        ->and(fn () => $date->validate('2025-02-29'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $date->validate('10.12.2026'))->toThrow(InvalidArgumentException::class)
        ->and(new ReviewActionInput('b', 'bool', 'B'))->validate('1')->toBeTrue()
        ->and((new ReviewActionInput('b', 'bool', 'B'))->validate('false'))->toBeFalse()
        ->and(fn () => (new ReviewActionInput('b', 'bool', 'B'))->validate('maybe'))->toThrow(InvalidArgumentException::class)
        ->and($text->validate(' abc '))->toBe('abc')
        ->and(fn () => $text->validate('abcdef'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $text->validate("a\nb"))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $text->validate(['x']))->toThrow(InvalidArgumentException::class);
});

it('shows an action with inputs in the lists only for a source that takes them', function () {
    $rows = afinaMcpOps()->reviews([])['sources'];
    $agent = afinaMcpOps()->reviewsForAgent([])['sources'][0]['items'][0]['actions'];

    expect(array_column($rows[0]['items'][0]['actions'], 'key'))->toBe(['alternative', 'plain'])
        ->and($rows[0]['items'][0]['actions'][0]['inputs'][1]['type'])->toBe('date')
        ->and(array_column($rows[1]['items'][0]['actions'], 'key'))->toBe(['plain'])
        ->and($agent[0]['inputs'][0]['label'])->toBe('Channel');
});

it('hands the checked values to resolveWithInputs and keeps resolveWith for plain actions', function () {
    $ops = afinaMcpOps();
    $result = $ops->reviewAct(['inputs' => $this->good + ['consent' => '1', 'note' => ' hi '], 'extra' => 1] + $this->base);

    expect($result['action'])->toBe('alternative')
        ->and($this->source->calls)->toBe([['inputs', '1', 'alternative', 'Agreed', ['channel' => 'post', 'agreed_on' => '2026-12-10', 'note' => 'hi', 'consent' => true]]]);

    $this->source->open = true;
    $ops->reviewAct(['action' => 'plain'] + $this->base);

    expect(end($this->source->calls))->toBe(['plain', '1', 'plain', 'Agreed']);
});

it('refuses wrong inputs before calling the source', function () {
    $ops = afinaMcpOps();
    $bad = fn (array $inputs) => afinaInputFailure(fn () => $ops->reviewAct(['inputs' => $inputs] + $this->base));

    expect($bad($this->good + ['other' => 'x'])?->extra['errors'])->toHaveKey('inputs.other')
        ->and($bad(['channel' => 'post'])?->extra['errors'])->toHaveKey('inputs.agreed_on')
        ->and($bad(['channel' => 'fax', 'agreed_on' => '2026-12-10'])?->extra['errors'])->toHaveKey('inputs.channel')
        ->and($bad(['channel' => 'post', 'agreed_on' => '2026-02-30'])?->extra['errors'])->toHaveKey('inputs.agreed_on')
        ->and($bad($this->good + ['note' => str_repeat('a', 11)])?->extra['errors'])->toHaveKey('inputs.note')
        ->and(afinaInputFailure(fn () => $ops->reviewAct($this->base))?->extra['errors'])->toHaveKey('inputs.channel')
        ->and(afinaInputFailure(fn () => $ops->reviewAct(['inputs' => 'x'] + $this->base))?->extra['errors'])->toHaveKey('inputs')
        ->and(afinaInputFailure(fn () => $ops->reviewAct(['action' => 'plain', 'inputs' => ['a' => 'b']] + $this->base))?->extra['errors'])->toHaveKey('inputs.a')
        ->and($this->source->calls)->toBe([]);
});

it('turns a refusal of the package into a conflict and refuses an action the source cannot take', function () {
    $ops = afinaMcpOps();

    expect(afinaInputFailure(fn () => $ops->reviewAct(['inputs' => $this->good + ['note' => 'refuse']] + $this->base))?->error)->toBe('afina.conflict')
        ->and(afinaInputFailure(fn () => $ops->reviewAct(['source' => 'noinputs', 'inputs' => $this->good] + $this->base))?->error)->toBe('invalid');
});

it('takes inputs through the manager form and the MCP tool, with the agent rules unchanged', function () {
    $page = (string) afinaManagerGet(['tab' => 'reviews', 'source' => 'inputs'])->getContent();
    $post = afinaManagerPost('reviewAct', $this->base + ['inputs' => $this->good]);

    expect($page)->toContain('name="inputs[channel]"')->toContain('type="date"')->toContain('name="inputs[consent]"')->toContain('<option value="post">')
        ->and($post->getStatusCode())->toBe(303)
        ->and($this->source->calls[0][4])->toBe($this->good);

    $this->source->open = true;
    $noConfirm = afinaMcpCall(ReviewActTool::class, ['inputs' => $this->good, 'confirm' => false] + $this->base);
    $ok = afinaMcpCall(ReviewActTool::class, ['inputs' => $this->good, 'confirm' => true, 'reason' => ' '] + $this->base);
    $listed = afinaMcpCall(ReviewsTool::class, ['source' => 'inputs']);

    expect($noConfirm['ok'])->toBeFalse()->and($ok['ok'])->toBeTrue()
        ->and(end($this->source->calls)[3])->toBe('')
        ->and($listed['data']['sources'][0]['items'][0]['actions'][0]['inputs'][0]['key'])->toBe('channel');
});

it('translates the field labels and help for an agent', function () {
    $this->app->make('translator')->addLines(['k71.label' => 'Legal basis', 'k71.help' => 'Why the buyer agrees'], 'en', 'afina');
    $this->source->actions = [new ReviewAction('alternative', 'Alt', '', false, [
        new ReviewActionInput('basis', 'text', 'afina::k71.label', false, [], 'afina::k71.help'),
    ])];

    $input = afinaMcpOps()->reviewsForAgent([])['sources'][0]['items'][0]['actions'][0]['inputs'][0];

    expect($input['label'])->toBe('Legal basis')->and($input['help'])->toBe('Why the buyer agrees');
});

it('draws an empty first option for a required enum so nothing is preselected', function () {
    $page = (string) afinaManagerGet(['tab' => 'reviews', 'source' => 'inputs'])->getContent();

    expect($page)->toMatch('/<select name="inputs\[channel\]" required>\s*<option value=""><\/option>\s*<option value="email">/');
});

it('lets the manager choose yes, no or nothing for a boolean field', function () {
    $page = (string) afinaManagerGet(['tab' => 'reviews', 'source' => 'inputs'])->getContent();

    expect($page)->toMatch('/<select name="inputs\[consent\]"\s*>\s*<option value=""><\/option>\s*<option value="1">Yes<\/option>\s*<option value="0">No<\/option>/');
});

it('passes a submitted false through and omits an optional field of only spaces', function () {
    $ops = afinaMcpOps();
    $ops->reviewAct(['inputs' => $this->good + ['consent' => '0', 'note' => "  \t "]] + $this->base);

    expect($this->source->calls[0][4])->toBe(['channel' => 'post', 'agreed_on' => '2026-12-10', 'consent' => false]);
});

it('still refuses a required field of only spaces', function () {
    $e = afinaInputFailure(fn () => afinaMcpOps()->reviewAct(['inputs' => ['channel' => '   ', 'agreed_on' => '2026-12-10']] + $this->base));

    expect($e?->extra['errors'])->toHaveKey('inputs.channel');
});

it('refuses a malformed inputs shape from the manager form before the source is called', function () {
    foreach ([['channel' => ['post'], 'agreed_on' => '2026-12-10'], $this->good + ['note' => ['x']], $this->good + ['bad' => ['x']], ['post'], 'x'] as $inputs) {
        afinaManagerPost('reviewAct', $this->base + ['inputs' => $inputs]);
    }

    expect($this->source->calls)->toBe([]);

    $ops = afinaMcpOps();
    $bad = fn ($inputs) => afinaInputFailure(fn () => $ops->reviewAct(['inputs' => $inputs] + $this->base));

    expect($bad(['post'])?->extra['errors'])->toHaveKey('inputs')
        ->and($bad(['consent' => ['1']] + $this->good)?->extra['errors'])->toHaveKey('inputs.consent')
        ->and($this->source->calls)->toBe([]);

    $this->source->open = true;
    afinaManagerPost('reviewAct', ['action' => 'plain'] + $this->base);

    expect(end($this->source->calls)[1])->toBe('1');
});

it('refuses enum options a submitted value could never match', function () {
    foreach ([' post', 'post ', ' ', "po\tst", "a\nb"] as $option) {
        expect(fn () => new ReviewActionInput('channel', 'enum', 'Channel', false, ['email', $option]))->toThrow(InvalidArgumentException::class);
    }

    expect((new ReviewActionInput('channel', 'enum', 'Channel', false, ['a b', 'é']))->validate('a b'))->toBe('a b');
});

it('refuses input keys that do not start with a letter, which PHP could turn into a list', function (string $key) {
    expect(fn () => new ReviewActionInput($key, 'text', 'L'))->toThrow(InvalidArgumentException::class, 'must start with a letter');
})->with(['0', '12', '-5', '_note']);

it('keeps a long translation key readable and still masks a token in plain text', function () {
    $key = 'aExample::global.review_action_send_the_invoice_anyway_confirm';
    $token = str_repeat('a1B2', 10);
    $row = (new ReviewAction('a', $key, $key, false, [['key' => 'k', 'label' => $key, 'help' => $key]]))->toArray();
    $plain = (new ReviewAction('a', "Use {$token}", "Use {$token}", false, [['key' => 'k', 'label' => "Use {$token}", 'help' => "Use {$token}"]]))->toArray();

    expect([$row['label'], $row['confirm'], $row['inputs'][0]['label'], $row['inputs'][0]['help']])->toBe([$key, $key, $key, $key])
        ->and([$plain['label'], $plain['confirm'], $plain['inputs'][0]['label'], $plain['inputs'][0]['help']])->each->toBe('Use ********');
});

it('offers the countries by name and hands over the code', function () {
    $input = new ReviewActionInput('country', 'country', 'Country', true);
    $this->source->actions = [new ReviewAction('move', 'Move', inputs: [$input])];
    $html = (string) afinaManagerGet(['tab' => 'reviews', 'source' => 'inputs'])->getContent();

    expect($html)->toMatch('~<select name="inputs\[country\]"\s+required[^>]*>\s*<option value=""></option>~')->toContain('<option value="SK">Slovakia</option>', '<option value="AE">')
        ->and($input->validate('sk'))->toBe('SK')->and($input->validate('Slovakia'))->toBe('SK')
        ->and(fn () => $input->validate('XX'))->toThrow(InvalidArgumentException::class, 'two-letter country code')
        ->and(fn () => $input->validate(''))->toThrow(InvalidArgumentException::class, 'required');
});
