<?php

namespace Elcreator\aFina\Admin;

use Elcreator\aFina\BuyerMail\BuyerMail;
use Elcreator\aFina\BuyerMail\BuyerMailMessage;
use Elcreator\aFina\BuyerMail\BuyerMails;
use Elcreator\aFina\BuyerMail\BuyerMailSenders;
use Elcreator\aFina\BuyerMail\BuyerMailSetting;
use Elcreator\aFina\BuyerMail\BuyerMailTransport;
use Elcreator\aFina\BuyerMail\DeclaresBuyerMail;
use Elcreator\aFina\BuyerMail\MailFormat;
use Elcreator\aFina\BuyerMail\MailTemplate;
use Elcreator\aFina\BuyerMail\MailTemplateSetting;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Documents\Issuers\IssuerRegistry;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * What the E-mail tab of the module shows ({@see BuyerMailLog} gives the log), and its test e-mail. Reading needs VIEW; the settings and texts are
 * changed through {@see SettingAdmin} like any versioned setting, so nothing is written here.
 */
final class BuyerMailAdmin
{
    /** A closure `(string $elementId): string` bound under this name replaces the CMS's editor. */
    public const EDITOR = 'afina.buyer_mail_editor';
    public const EDITOR_ELEMENT = 'af-mail-body';

    private const ENVIRONMENTS = ['live', 'test'];

    public function __construct(private Container $app, private Access $access, private ?WriteGate $gate = null, private ?BuyerMailLog $log = null)
    {
    }

    /**
     * The body as the form sends it, with what an editor does to it undone: line ends, encoded placeholders, and an
     * address put in front of the buyer's link, which is a whole address by itself.
     */
    public static function fromEditor(string $body): string
    {
        return (string) preg_replace('~\b(href|src)\s*=\s*(["\'])(?:[^"\'{}?#=]*/)?(?=\{\{\s*params\.DOCUMENT_URL\s*\}\})~i', '$1=$2',
            MailTemplate::normalized(str_replace("\r\n", "\n", $body)));
    }

    /**
     * @param array<string, string> $filters `purpose`, `language`, of the log `log_*` and `page`, and of the e-mails of other packages `mails_*`
     * @param array<string, string>|null $draft `subject` and `body` as typed, to preview them instead of the stored text
     * @return array<string, mixed>
     */
    public function tab(array $filters, ?array $draft = null): array
    {
        $this->access->require(Permissions::VIEW);

        if (!Schema::hasTable(BuyerMails::TABLE)) {
            return ['installed' => false];
        }

        $settings = $this->app->make(BuyerMailSetting::class);
        $purposes = [];

        foreach (self::ENVIRONMENTS as $environment) {
            foreach (BuyerMail::PURPOSES as $purpose) {
                $purposes[$environment][$purpose] = $settings->of($environment, $purpose);
            }
        }

        $services = $this->services();

        return [
            'installed' => true,
            'environments' => self::ENVIRONMENTS,
            'purposes' => $purposes,
            'services' => $services,
            'unable' => self::unable($purposes, $services),
            'sender_missing' => $this->siteConfig('emailsender') === '' && self::usesAfina($purposes),
            'template' => $this->template($filters, $draft),
            'package_mails' => (new PackageMailLog($this->app, $this->access))->list(['package' => $filters['mails_package'] ?? '',
                'order' => $filters['mails_order'] ?? '', 'page' => $filters['mails_page'] ?? '']),
        ] + $this->log($filters);
    }

    /**
     * @param array<string, string> $filters
     * @return array{log: ?array<string, mixed>, log_failure: ?AdminFailure} a refused filter leaves the rest of the tab
     */
    private function log(array $filters): array
    {
        $wanted = ['limit' => Operations::PAGE_LIMIT, 'page' => $filters['page'] ?? ''];

        foreach (['order', 'document', 'purpose', 'status', 'environment'] as $key) {
            $wanted[$key] = $filters['log_' . $key] ?? '';
        }

        try {
            return ['log' => $this->log?->list($wanted), 'log_failure' => null];
        } catch (AdminFailure $e) {
            return ['log' => null, 'log_failure' => $e];
        }
    }

    /**
     * Sends the saved text with sample values to the signed-in manager, and to nobody else.
     *
     * @param array<string, mixed> $a `purpose`, `language`
     * @return array{purpose: string, language: string}
     */
    public function test(array $a): array
    {
        $this->access->require(Permissions::MANAGE);

        if ($this->access->channel !== Access::MANAGER) {
            throw new AdminFailure('forbidden', 'A test e-mail is sent from the manager screen.', 403);
        }

        $this->gate?->check(false);
        [$purpose, $language] = $this->chosen($a);
        $address = $this->managerAddress();

        if ($address === '') {
            throw AdminFailure::refused('Your manager account has no valid e-mail address. Set one in your profile and try again.');
        }

        try {
            $outcome = $this->app->make(BuyerMailTransport::class)->send(new BuyerMailMessage('test-' . Str::uuid(), $purpose,
                $this->fallbacks($language), $address, $this->sample($purpose)));
        } catch (\Throwable $e) {
            throw AdminFailure::refused('It is not known whether the test e-mail was sent (' . class_basename($e) . '). Check your inbox before you try again.');
        }

        if ($outcome->status !== BuyerMail::SENT) {
            throw AdminFailure::refused(in_array($outcome->status, [BuyerMail::FAILED, BuyerMail::SKIPPED], true)
                ? "The test e-mail was not sent: {$outcome->code}."
                : "It is not known whether the test e-mail was sent: {$outcome->code}. Check your inbox before you try again.");
        }

        return ['purpose' => $purpose, 'language' => $language];
    }

    /**
     * @param array<string, mixed> $a
     * @return array{0: string, 1: string} purpose and language, the defaults where none is given
     */
    private function chosen(array $a): array
    {
        $purpose = is_string($a['purpose'] ?? null) && in_array($a['purpose'], BuyerMail::PURPOSES, true) ? $a['purpose'] : BuyerMail::INVOICE;
        $language = strtolower(trim(is_string($a['language'] ?? null) ? $a['language'] : ''));

        if (preg_match('/^[a-z]{2,3}(-[a-z0-9]{2,8})?$/D', $language) !== 1) {
            $language = $this->fallbacks()[0];
        }

        return [$purpose, $language];
    }

    /**
     * @param array<string, string> $filters
     * @param array<string, string>|null $draft
     * @return array<string, mixed>
     */
    private function template(array $filters, ?array $draft): array
    {
        [$purpose, $language] = $this->chosen($filters);
        $templates = $this->app->make(MailTemplateSetting::class);
        $stored = $templates->value(MailTemplateSetting::key($purpose, $language));
        // A language without a text of its own shows the one that would be used.
        $found = $templates->find($purpose, $this->fallbacks($language));
        $text = ['subject' => (string) ($found['subject'] ?? ''), 'body' => (string) ($found['body'] ?? '')];
        $shown = $draft === null ? $text : ['subject' => trim($draft['subject'] ?? ''), 'body' => self::fromEditor(trim($draft['body'] ?? ''))];
        $problem = null;

        foreach (['subject', 'body'] as $part) {
            $problem ??= MailTemplate::problem($purpose, $shown[$part]);
        }

        // A draft is saved for the chosen language, whatever text it started from.
        $sample = MailFormat::params($this->sample($purpose), $draft === null ? (string) ($found['language'] ?? $language) : $language);

        return [
            'purpose' => $purpose,
            'language' => $language,
            'languages' => $this->languages($language),
            'stored' => $stored !== null,
            'shipped' => MailTemplateSetting::shipped($purpose, $language) !== null,
            'from' => $found['language'] ?? null,
            'subject' => $shown['subject'],
            'body' => $shown['body'],
            'draft' => $draft !== null,
            'problem' => $problem,
            'preview' => $problem !== null || $shown['body'] === '' ? null : [
                'subject' => MailTemplate::render($shown['subject'], $sample, false),
                'body' => MailTemplate::render($shown['body'], $sample, true),
            ],
            'placeholders' => array_map(static fn (string $name) => "{{ params.{$name} }}", MailTemplate::PARAMS[$purpose]),
            'conditions' => array_map(static fn (string $name) => "{% if params.{$name} %}{% endif %}", [...MailTemplate::PARAMS[$purpose], ...MailTemplate::FLAGS[$purpose]]),
            'max_subject' => MailTemplateSetting::MAX_SUBJECT,
            'max_body' => MailTemplateSetting::MAX_BODY,
            'editor' => $this->access->can(Permissions::MANAGE) ? $this->editor() : '',
        ];
    }

    /** @return list<string> where a text is looked for, in the order {@see BuyerMailRun} does it for an order in $language */
    private function fallbacks(?string $language = null): array
    {
        return MailTemplateSetting::languages($language, $this->siteConfig('s_lang_default'), $this->siteConfig('lang_code'));
    }

    /** @return list<string> languages offered in the editor */
    private function languages(string $current): array
    {
        $codes = [$current, ...$this->fallbacks()];

        foreach (DB::table('afina_settings')->where('kind', MailTemplateSetting::KIND)->orderBy('setting_id')->pluck('setting_id') as $id) {
            $codes[] = explode('.', (string) $id, 2)[1] ?? '';
        }

        foreach (glob(dirname(__DIR__, 2) . '/lang/*/buyer_mail.php') ?: [] as $file) {
            $codes[] = basename(dirname($file));
        }

        $codes = array_values(array_unique(array_filter($codes, static fn (string $code) => preg_match('/^[a-z]{2,3}(-[a-z0-9]{2,8})?$/D', $code) === 1)));
        sort($codes);

        return $codes;
    }

    /** @return array<string, string|bool> what preview and test e-mail show in place of an order's values */
    private function sample(string $purpose): array
    {
        $values = [
            'INVOICE_NUMBER' => '2027-0001', 'PROFORMA_NUMBER' => 'P-2027-0001', 'CORRECTION_NUMBER' => 'C-2027-0001', 'ORDER_NUMBER' => '1001',
            'CUSTOMER_NAME' => 'Jane Buyer', 'SHOP_NAME' => $this->siteConfig('site_name') ?: 'Sample shop', 'TOTAL' => '123.00 EUR',
            'ISSUE_DATE' => '2027-01-15', 'DUE_DATE' => '2027-01-29', 'DOCUMENT_URL' => 'https://example.com/sample-document',
            'PAID' => true, 'ATTACHED' => false,
        ];

        return array_intersect_key($values, array_flip([...MailTemplate::PARAMS[$purpose], ...MailTemplate::FLAGS[$purpose]]));
    }

    /**
     * Each connected service: what it can send for buyers, or why aFina does not control or e-mail it.
     *
     * @return list<array{provider: string, account: string, environment: string, kind: string, problems: array<string, ?string>}>
     *         kind: sender, not_mailed (the service delivers its documents itself) or outside (no sender registered);
     *         problems: per purpose null when the sender can, else a code, `UNKNOWN` when it could not say
     */
    private function services(): array
    {
        if (!ConnectionRepository::installed()) {
            return [];
        }

        $senders = $this->app->make(BuyerMailSenders::class);
        $registry = $this->app->make(IssuerRegistry::class);
        $connections = array_filter($this->app->make(ConnectionRepository::class)->list(), static fn (Connection $c) => $c->status() !== 'disabled');
        $services = [];

        foreach ($connections as $connection) {
            $provider = $connection->provider();
            $sender = $senders->get($provider);
            $issuer = $registry->get($provider);
            $barred = $issuer instanceof DeclaresBuyerMail ? !$issuer->mailsBuyer() : in_array($provider, BuyerMails::NOT_MAILED, true);
            $problems = [];

            if (!$barred && $sender !== null) {
                foreach (BuyerMail::PURPOSES as $purpose) {
                    try {
                        $problems[$purpose] = $sender->problem($connection->environment(), $connection->id(), $purpose);
                    } catch (\Throwable) {
                        $problems[$purpose] = 'UNKNOWN';
                    }
                }
            }

            $services[] = [
                'provider' => $provider,
                'account' => $connection->accountKeyProvisional() ? '' : $connection->accountKey(),
                'environment' => $connection->environment(),
                'kind' => $barred ? 'not_mailed' : ($sender === null ? 'outside' : 'sender'),
                'problems' => $problems,
            ];
        }

        return $services;
    }

    /**
     * Purposes whose chosen sender `service` cannot send on any connection: they stay unsent, aFina does not replace it.
     *
     * @return list<array{environment: string, purpose: string}>
     */
    private static function unable(array $purposes, array $services): array
    {
        $out = [];

        foreach ($purposes as $environment => $set) {
            foreach ($set as $purpose => $setting) {
                $can = array_filter($services, static fn (array $s) => $s['environment'] === $environment && $s['kind'] === 'sender' && $s['problems'][$purpose] === null);

                if ($setting['on'] && $setting['sender'] === BuyerMail::SERVICE && $can === []) {
                    $out[] = ['environment' => $environment, 'purpose' => $purpose];
                }
            }
        }

        return $out;
    }

    private static function usesAfina(array $purposes): bool
    {
        foreach ($purposes as $set) {
            foreach ($set as $setting) {
                if ($setting['on'] && $setting['sender'] === BuyerMail::AFINA) {
                    return true;
                }
            }
        }

        return false;
    }

    private function managerAddress(): string
    {
        $address = $this->access->userId > 0 && Schema::hasTable('user_attributes')
            ? trim((string) DB::table('user_attributes')->where('internalKey', $this->access->userId)->value('email'))
            : '';

        return filter_var($address, FILTER_VALIDATE_EMAIL) !== false ? $address : '';
    }

    private function editor(): string
    {
        if ($this->app->bound(self::EDITOR)) {
            return (string) ($this->app->make(self::EDITOR))(self::EDITOR_ELEMENT);
        }

        if (!function_exists('evo') || !method_exists(evo(), 'invokeEvent') || !evo()->getConfig('use_editor')) {
            return '';
        }

        try {
            return implode('', (array) evo()->invokeEvent('OnRichTextEditorInit', [
                'editor' => evo()->getConfig('which_editor', 'TinyMCE5'), 'elements' => [self::EDITOR_ELEMENT],
                'height' => '400px', 'contentType' => 'htmlmixed', 'options' => [],
            ]));
        } catch (\Throwable) {
            return ''; // the plain textarea
        }
    }

    private function siteConfig(string $key): string
    {
        return function_exists('evo') ? trim((string) evo()->getConfig($key)) : '';
    }
}
