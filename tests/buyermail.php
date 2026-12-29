<?php

/** Helpers for the e-mails to buyers. */

use Elcreator\aFina\BuyerMail\BuyerMailMessage;
use Elcreator\aFina\BuyerMail\BuyerMailSenders;
use Elcreator\aFina\BuyerMail\BuyerMailSetting;
use Elcreator\aFina\BuyerMail\BuyerMailTransport;
use Elcreator\aFina\BuyerMail\BuyerMails;
use Elcreator\aFina\BuyerMail\MailOutcome;
use Elcreator\aFina\Commerce\NotFoundException;
use Elcreator\aFina\Commerce\OrderCustomer;
use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Documents\Issuers\DocumentIssuers;
use Elcreator\aFina\Documents\Issuers\IssuerRegistry;
use Elcreator\aFina\Settings\SettingDecision;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use PHPMailer\PHPMailer\SMTP;

defined('EVO_MANAGER_PATH') || define('EVO_MANAGER_PATH', AFINA_TEST_ROOT . '/manager/');

defined('EVO_SANITIZE_SEED') || define('EVO_SANITIZE_SEED', 'sanitize_seed_test');

/** A mail server that answers what a test tells it to; PHPMailer does the rest. */
final class AfinaFakeSmtp extends SMTP
{
    /** @var list<string> */
    public array $received = [];

    /** @param array<string, string> $answers by the start of the command; '' is no answer in time */
    public function __construct(private array $answers = [])
    {
    }

    public function connected()
    {
        return true;
    }

    public function client_send($data, $command = '')
    {
        $this->received[] = $data;

        return strlen($data);
    }

    protected function get_lines()
    {
        $command = rtrim((string) end($this->received));

        return $this->answers[$command] ?? $this->answers[explode(' ', $command)[0]] ?? ($command === 'DATA' ? "354 go on\r\n" : "250 ok\r\n");
    }

    public function text(): string
    {
        return implode('', $this->received);
    }
}

/** The parts of the CMS its mailer and sendmail() use. */
final class AfinaMailCms extends Container
{
    public bool $debug = false;
    public string $method = 'smtp';
    /** @var list<string> */
    public array $events = [];
    public ?AfinaFakeSmtp $smtp = null;
    public ?Throwable $throw = null;

    public function __construct()
    {
        $this->bind('MODxMailer', static fn (self $cms) => (new EvolutionCMS\Mail())->init($cms));
        $this->instance('config', new Illuminate\Config\Repository(['cms' => ['settings' => ['smtppw' => 'smtp-word']]]));
        $this->smtp = new AfinaFakeSmtp();
    }

    public function getConfig(string $name, mixed $default = null): mixed
    {
        return ['email_method' => $this->method, 'emailsender' => 'shop@example.test', 'site_name' => 'Shop', 'evo_charset' => 'UTF-8', 'smtp_secure' => 'none', 'smtp_port' => 25, 'manager_language' => 'en'][$name] ?? $default;
    }

    public function getPhpCompat(): object
    {
        return new class {
            public function entities($text)
            {
                return $text;
            }
        };
    }

    public function getMail(): EvolutionCMS\Mail
    {
        return $this->make('MODxMailer');
    }

    public function logEvent(...$event): void
    {
        $this->events[] = print_r($event, true);
    }

    public function setConfig(...$config): void
    {
    }

    /** As EvolutionCMS\Core::sendmail(). */
    public function sendmail(array $p): bool
    {
        $mail = $this->getMail();
        $mail->setSMTPInstance($this->smtp);

        foreach (explode(',', $p['to']) as $address) {
            [$name, $address] = $mail->address_split($address);
            $mail->AddAddress($address, $name);
        }

        $mail->setFrom($mail->From, $this->getConfig('site_name'));
        $mail->Subject = $p['subject'];
        $mail->Body = $p['body'];

        if ($this->throw !== null) {
            throw $this->throw;
        }

        return $mail->send();
    }
}

/** Keeps what it is given and answers with the next outcome, sent when none is left. */
final class AfinaFakeMailTransport implements BuyerMailTransport
{
    /** @var list<BuyerMailMessage> */
    public array $messages = [];
    /** @var list<MailOutcome|Throwable> */
    public array $outcomes = [];

    public function send(BuyerMailMessage $message): MailOutcome
    {
        $this->messages[] = $message;
        $outcome = array_shift($this->outcomes) ?? MailOutcome::sent();

        return $outcome instanceof Throwable ? throw $outcome : $outcome;
    }
}

final class AfinaMailOrders implements OrderProviderInterface
{
    /** @var array<string, OrderSnapshot|Throwable> */
    public array $orders = [];

    public function get(string $localId): OrderSnapshot
    {
        $order = $this->orders[$localId] ?? throw new NotFoundException();

        return $order instanceof Throwable ? throw $order : $order;
    }
}

function afinaMailOrder(string $id = '42', ?string $email = 'Jana@Example.test', ?string $customer = null, array $more = []): OrderSnapshot
{
    $from = afinaIssuerOrder($id);
    $with = ['customer' => new OrderCustomer(OrderCustomer::PERSON, email: $email), 'customerId' => $customer] + $more;

    return new OrderSnapshot(...array_map(static fn ($p) => $with[$p->getName()] ?? $from->{$p->getName()}, (new ReflectionClass(OrderSnapshot::class))->getConstructor()->getParameters()));
}

function afinaMailsOn(?string $connection = null): BuyerMails
{
    $app = Illuminate\Container\Container::getInstance();

    return new BuyerMails($app->make(BuyerMailSetting::class), $app->make(BuyerMailSenders::class), new Elcreator\aFina\Documents\DocumentQueries($connection),
        $app->make(DocumentIssuers::class), $app->make(IssuerRegistry::class), connection: $connection);
}

function afinaMailSettings(array $value, string $actor = 'manager:1', string $environment = 'test'): void
{
    $setting = Illuminate\Container\Container::getInstance()->make(BuyerMailSetting::class);
    $key = BuyerMailSetting::key($environment);
    $current = $setting->read($key);
    DB::transaction(fn () => $setting->write($key, $setting->validate($key, $value, $current, false), $current, new SettingDecision($actor)));
}

const AFINA_MAILS_BY_SERVICE = ['invoice' => ['on' => true, 'sender' => 'service'], 'proforma' => ['on' => true, 'sender' => 'service'],
    'correction' => ['on' => true, 'sender' => 'service'], 'payment_thanks' => ['on' => true, 'sender' => 'service']];
