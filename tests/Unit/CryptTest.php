<?php

use Elcreator\aFina\Security\Crypt;
use Elcreator\aFina\Security\CryptException;
use Elcreator\aFina\Security\SecretMask;

const AFINA_DEMO_SECRET = 'demo-secret-sk_test_4eC39HqLyjWDarjtT1zdp7dc';

afterEach(function () {
    putenv('AFINA_SECRET');
    putenv('AFINA_SECRET_PREVIOUS');
});

it('round-trips and uses a fresh nonce each time', function () {
    $crypt = new Crypt(Crypt::generateKey());

    $a = $crypt->encrypt(AFINA_DEMO_SECRET);
    $b = $crypt->encrypt(AFINA_DEMO_SECRET);

    expect($a)->toStartWith('afn1:')->not->toBe($b)->not->toContain(AFINA_DEMO_SECRET)
        ->and($crypt->decrypt($a))->toBe(AFINA_DEMO_SECRET);
});

it('derives a stable keyed hash per purpose that a bare sha256 does not reproduce', function () {
    $key = Crypt::generateKey();
    $crypt = new Crypt($key);
    $hash = $crypt->keyedHash('customer:42', 'mcp-subject');

    expect($hash)->toMatch('/^[0-9a-f]{64}$/')
        ->and((new Crypt($key))->keyedHash('customer:42', 'mcp-subject'))->toBe($hash)
        ->and($hash)->not->toBe(hash('sha256', 'customer:42'))
        ->and($crypt->keyedHash('customer:42', 'other'))->not->toBe($hash)
        ->and((new Crypt(Crypt::generateKey()))->keyedHash('customer:42', 'mcp-subject'))->not->toBe($hash)
        ->and(fn () => $crypt->keyedHash('customer:42', ''))->toThrow(CryptException::class);
});

it('makes keyed marks that a rotated key still checks, and says when the key is gone', function () {
    $old = Crypt::generateKey();
    $new = Crypt::generateKey();
    $mark = (new Crypt($old))->mark('S23', 'settings');

    expect($mark)->toMatch('/^[0-9a-f]{8}:[0-9a-f]{64}$/')
        ->and((new Crypt($old))->checkMark($mark, 'S23', 'settings'))->toBeTrue()
        ->and((new Crypt($new, [$old]))->checkMark($mark, 'S23', 'settings'))->toBeTrue()
        ->and((new Crypt($new, [$old]))->checkMark($mark, 'S24', 'settings'))->toBeFalse()
        ->and((new Crypt($old))->checkMark($mark, 'S23', 'other'))->toBeFalse()
        ->and((new Crypt($new))->checkMark($mark, 'S23', 'settings'))->toBeNull();
});

it('detects tampering with any part of the ciphertext', function (int $offset) {
    $crypt = new Crypt(Crypt::generateKey());
    $raw = base64_decode(substr($crypt->encrypt(AFINA_DEMO_SECRET), 5));
    $raw[$offset] = chr(ord($raw[$offset]) ^ 1);

    expect(fn () => $crypt->decrypt('afn1:' . base64_encode($raw)))->toThrow(CryptException::class);
})->with([0, 12, 28, 30]); // nonce, tag, ciphertext

it('rejects malformed input', function (string $payload) {
    expect(fn () => (new Crypt(Crypt::generateKey()))->decrypt($payload))->toThrow(CryptException::class);
})->with(['', 'plaintext', 'afn1:', 'afn1:!!!', 'afn1:' . 'QUJD', 'afn2:' . 'QUJD']);

it('binds ciphertext to its context', function () {
    $crypt = new Crypt(Crypt::generateKey());
    $cipher = $crypt->encrypt(AFINA_DEMO_SECRET, 'connection:a');

    expect(fn () => $crypt->decrypt($cipher, 'connection:b'))->toThrow(CryptException::class);
});

it('rejects weak or malformed keys', function (string $key) {
    expect(fn () => new Crypt($key))->toThrow(CryptException::class);
})->with(['', 'password', base64_encode('short'), str_repeat('a', 63)]);

it('accepts hex and prefixed base64 forms of the same key', function () {
    $bytes = random_bytes(32);
    $cipher = (new Crypt(bin2hex($bytes)))->encrypt('x');

    expect((new Crypt('base64:' . base64_encode($bytes)))->decrypt($cipher))->toBe('x');
});

it('reports needsRotation only for values under a previous key', function () {
    $old = Crypt::generateKey();
    $new = Crypt::generateKey();
    $oldCipher = (new Crypt($old))->encrypt(AFINA_DEMO_SECRET);

    $rotating = new Crypt($new, [$old]);

    expect($rotating->needsRotation($oldCipher))->toBeTrue()
        ->and($rotating->decrypt($oldCipher))->toBe(AFINA_DEMO_SECRET);

    $rewritten = $rotating->rotate($oldCipher);

    expect($rotating->needsRotation($rewritten))->toBeFalse()
        ->and((new Crypt($new))->decrypt($rewritten))->toBe(AFINA_DEMO_SECRET);
});

it('cannot read a value once its key is dropped', function () {
    $cipher = (new Crypt(Crypt::generateKey()))->encrypt('x');

    expect(fn () => (new Crypt(Crypt::generateKey()))->needsRotation($cipher))->toThrow(CryptException::class);
});

it('bounds the number of previous keys', function () {
    $keys = array_map(fn () => Crypt::generateKey(), range(0, Crypt::MAX_PREVIOUS_KEYS));

    expect(fn () => new Crypt(Crypt::generateKey(), $keys))->toThrow(CryptException::class);
});

it('prefers AFINA_SECRET over the file and reads previous keys', function () {
    $file = AFINA_TEST_ROOT . '/core/custom/afina.secret';
    $fileKey = Crypt::generateKey();
    file_put_contents($file, $fileKey . "\n");

    expect(Crypt::fromEnvironment($file)->decrypt((new Crypt($fileKey))->encrypt('f')))->toBe('f');

    $envKey = Crypt::generateKey();
    putenv('AFINA_SECRET=' . $envKey);
    putenv('AFINA_SECRET_PREVIOUS=' . $fileKey);
    $crypt = Crypt::fromEnvironment($file);

    expect($crypt->needsRotation((new Crypt($fileKey))->encrypt('f')))->toBeTrue()
        ->and($crypt->needsRotation($crypt->encrypt('f')))->toBeFalse();
});

it('fails closed without any key', function () {
    expect(fn () => Crypt::fromEnvironment(AFINA_TEST_ROOT . '/core/custom/missing.secret'))
        ->toThrow(CryptException::class, 'No encryption key is configured.');
});

it('provisions a secret file once without overwriting', function () {
    $file = AFINA_TEST_ROOT . '/core/custom/provisioned.secret';

    expect(Crypt::provisionFile($file))->toBeTrue();
    $first = file_get_contents($file);

    expect(Crypt::provisionFile($file))->toBeFalse()
        ->and(file_get_contents($file))->toBe($first)
        ->and(Crypt::fromEnvironment($file))->toBeInstanceOf(Crypt::class);
});

it('opens a new secret file under a 0077 umask and restores the umask', function () {
    // Records the umask in effect when the file is opened, before any chmod could run.
    $probe = new class {
        public static ?int $openUmask = null;
        public $context;

        public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
        {
            self::$openUmask = umask();

            return true;
        }

        public function stream_write(string $data): int
        {
            return strlen($data);
        }

        public function stream_close(): void
        {
        }

        public function stream_metadata(string $path, int $option, mixed $value): bool
        {
            return true;
        }

        /** The folder exists and is writable; the secret file does not exist yet. */
        public function url_stat(string $path, int $flags): array|false
        {
            return str_ends_with($path, '/folder') ? ['mode' => 040777] : false;
        }
    };
    stream_wrapper_register('afinaprobe', $probe::class);
    $previous = umask(0022);

    try {
        expect(Crypt::provisionFile('afinaprobe://folder/secret'))->toBeTrue()
            ->and($probe::$openUmask & 0077)->toBe(0077)
            ->and(umask())->toBe(0022);
    } finally {
        umask($previous);
        stream_wrapper_unregister('afinaprobe');
    }
})->skip(PHP_OS_FAMILY === 'Windows', 'umask() is a no-op on Windows.');

it('creates the secret file with mode 0600 under a permissive umask', function () {
    $file = AFINA_TEST_ROOT . '/core/custom/umask.secret';
    @unlink($file);
    $previous = umask(0022);

    try {
        expect(Crypt::provisionFile($file))->toBeTrue()
            ->and(fileperms($file) & 0777)->toBe(0600);
    } finally {
        umask($previous);
        @unlink($file);
    }
})->skip(PHP_OS_FAMILY === 'Windows', 'File modes are not supported on Windows.');

it('never puts keys, plaintext or ciphertext in exception messages', function () {
    $key = Crypt::generateKey();
    $crypt = new Crypt($key);
    $cipher = $crypt->encrypt(AFINA_DEMO_SECRET);
    $messages = [];

    foreach ([
        fn () => (new Crypt(Crypt::generateKey()))->decrypt($cipher),
        fn () => $crypt->decrypt('afn1:' . base64_encode(random_bytes(40))),
        fn () => new Crypt($key . 'x'),
    ] as $attempt) {
        try {
            $attempt();
        } catch (CryptException $e) {
            $messages[] = $e->getMessage();
        }
    }

    expect($messages)->toHaveCount(3);

    foreach ($messages as $message) {
        expect($message)->not->toContain(AFINA_DEMO_SECRET)->not->toContain($key)->not->toContain(substr($cipher, 5));
    }
});

it('masks secret fields and scrubs free text', function () {
    $masked = SecretMask::fields(['api_key' => AFINA_DEMO_SECRET, 'empty' => '', 'host' => 'h'], ['api_key', 'empty', 'absent']);

    expect($masked)->toBe(['api_key' => '********', 'empty' => '', 'host' => 'h'])
        ->and(json_encode($masked))->not->toContain(AFINA_DEMO_SECRET)
        ->and(SecretMask::scrub('Authorization failed for ' . AFINA_DEMO_SECRET, [AFINA_DEMO_SECRET, '']))
        ->toBe('Authorization failed for ********');
});

it('masks secrets at any depth of a nested structure', function () {
    $masked = SecretMask::tree([
        'order' => '1001',
        'total' => 1999,
        'Client_Secret' => AFINA_DEMO_SECRET,
        'empty_token' => '',
        'payer' => ['IBAN' => 'SK3112000000198742637541', 'note' => 'retry with token=' . AFINA_DEMO_SECRET],
        'lines' => [['sku' => 'A-1', 'password' => ['nested' => 'x']]],
    ], ['iban']);

    expect($masked)->toBe([
        'order' => '1001',
        'total' => 1999,
        'Client_Secret' => '********',
        'empty_token' => '',
        'payer' => ['IBAN' => '********', 'note' => 'retry with token=********'],
        'lines' => [['sku' => 'A-1', 'password' => '********']],
    ]);
});

it('masks only secret-named keys and keeps every other value verbatim', function () {
    $masked = SecretMask::secretKeys([
        'account_ref' => 'AB12CD34EF56GH78IJ90KL12MN34OP56QR78',
        'note' => "a  b\n\tc token=" . AFINA_DEMO_SECRET,
        'empty_token' => '',
        'payer' => ['api_key' => AFINA_DEMO_SECRET, 'name' => 'Jana  Novak'],
        'lines' => [['sku' => 'A-1', 'password' => ['nested' => 'x']]],
    ]);

    expect($masked)->toBe([
        'account_ref' => 'AB12CD34EF56GH78IJ90KL12MN34OP56QR78',
        'note' => "a  b\n\tc token=" . AFINA_DEMO_SECRET,
        'empty_token' => '',
        'payer' => ['api_key' => '********', 'name' => 'Jana  Novak'],
        'lines' => [['sku' => 'A-1', 'password' => '********']],
    ]);
});

it('leaves known long permission names readable, and masks everything else of that length, also when shaped like one', function () {
    $note = 'The Stripe key lacks the permission report_runs_and_report_types_read (or report_runs_and_report_types_write).';

    expect(SecretMask::redact($note))->toBe($note);

    foreach ([
        str_repeat('a1b2c3d4', 5),
        str_repeat('abcd', 9) . '==',
        'rk_' . 'live_' . str_repeat('abcdefgh', 4),
        str_repeat('a', 30) . '_read',
        'correct_horse_battery_staple_never_read',
        'plum_garden_river_stone_window_write',
        'my_report_runs_and_report_types_read',
        'report_runs_and_report_types_read_write',
        'report_runs_and_report_types_read1',
        'Report_Runs_And_Report_Types_Read',
        'report_runs_and_report_types_list',
        'v1/report_runs_and_report_types_read',
    ] as $token) {
        expect(SecretMask::redact("refused {$token} now"))->toBe('refused ' . SecretMask::MASK . ' now');
    }

    expect(SecretMask::redact('token=report_runs_and_report_types_read'))->toBe('token=' . SecretMask::MASK);
});
