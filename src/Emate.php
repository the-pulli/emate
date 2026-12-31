<?php

declare(strict_types=1);

namespace Pulli\Emate;

use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Mime\Address;

final class Emate
{
    private static string $symlinkTarget = '/Applications/MailMate.app/Contents/Resources/emate';

    private string $body = '';

    private Address|array|string $to = [];

    private Address|string $from = '';

    private string $subject = '';

    private Address|array|string $cc = [];

    private Address|array|string $bcc = [];

    private array|string $files = [];

    private Address|string $replyTo = '';

    private bool|string $markdown = false;

    private bool|string $encrypt = false;

    private bool|string $sign = false;

    private bool|string $sendNow = false;

    private EncryptionMode $encryptionMode = EncryptionMode::OpenPGP;

    private string $signature = '';

    private array $headers = [];

    /**
     * @throws InvalidArgumentException
     */
    private function __construct(array $options = [])
    {
        $this->body = $options['body'] ?? '';
        $this->to = $options['to'] ?? [];
        $this->from = $options['from'] ?? '';
        $this->subject = $options['subject'] ?? '';
        $this->cc = $options['cc'] ?? [];
        $this->bcc = $options['bcc'] ?? [];
        $this->files = $options['files'] ?? [];
        $this->replyTo = $options['reply_to'] ?? '';
        $this->markdown = $options['markdown'] ?? false;
        $this->encrypt = $options['encrypt'] ?? false;
        $this->sign = $options['sign'] ?? false;
        $this->sendNow = $options['send_now'] ?? false;
        $this->signature = $options['signature'] ?? '';
        $this->headers = $options['headers'] ?? [];
        $encryptionMode = $options['encryption_mode'] ?? 'openpgp';
        $this->encryptionMode = $this->resolveEncryptionMode($encryptionMode);

        $this->assertSingleLine($this->subject, 'subject');

        foreach ($this->headers as $header) {
            $this->assertSingleLine((string) $header, 'header');
        }
    }

    public static function from(array $options = []): self
    {
        return new self($options);
    }

    public static function compose(): self
    {
        return new self;
    }

    public function body(string $body): self
    {
        $this->body = $body;

        return $this;
    }

    public function to(Address|array|string $to): self
    {
        $this->to = $to;

        return $this;
    }

    public function sender(Address|string $from): self
    {
        $this->from = $from;

        return $this;
    }

    /**
     * @throws InvalidArgumentException
     */
    public function subject(string $subject): self
    {
        $this->assertSingleLine($subject, 'subject');
        $this->subject = $subject;

        return $this;
    }

    public function cc(Address|array|string $cc): self
    {
        $this->cc = $cc;

        return $this;
    }

    public function bcc(Address|array|string $bcc): self
    {
        $this->bcc = $bcc;

        return $this;
    }

    public function files(array|string $files): self
    {
        $this->files = $files;

        return $this;
    }

    public function replyTo(Address|string $replyTo): self
    {
        $this->replyTo = $replyTo;

        return $this;
    }

    public function markdown(bool|string $markdown = true): self
    {
        $this->markdown = $markdown;

        return $this;
    }

    public function encrypt(bool|string $encrypt = true): self
    {
        $this->encrypt = $encrypt;

        return $this;
    }

    public function sign(bool|string $sign = true): self
    {
        $this->sign = $sign;

        return $this;
    }

    public function sendNow(bool|string $sendNow = true): self
    {
        $this->sendNow = $sendNow;

        return $this;
    }

    /**
     * @throws InvalidArgumentException
     */
    public function encryptionMode(EncryptionMode|string $mode): self
    {
        $this->encryptionMode = $this->resolveEncryptionMode($mode);

        return $this;
    }

    public function signature(string $signature): self
    {
        $this->signature = $signature;

        return $this;
    }

    /**
     * @throws InvalidArgumentException
     */
    public function header(string $name, string $value): self
    {
        $this->assertSingleLine($name, 'header name');
        $this->assertSingleLine($value, 'header value');
        $this->headers[] = "$name: $value";

        return $this;
    }

    /**
     * @throws RuntimeException
     */
    public static function symlink(?string $folder = null): bool
    {
        $target = self::$symlinkTarget;

        if (! file_exists($target)) {
            throw new RuntimeException("MailMate is not installed. The emate command could not be found here: '$target'.");
        }

        $destination = $folder ?? getenv('HOME').'/bin';
        $link = $destination.'/emate';

        if (file_exists($link)) {
            return true;
        }

        if (! file_exists($destination)) {
            mkdir($destination, 0755, true);
        }

        return symlink($target, $link);
    }

    /**
     * @throws RuntimeException
     */
    public function mail(): void
    {
        passthru($this->commandString(), $exitCode);

        if ($exitCode !== 0) {
            throw new RuntimeException("emate command failed with exit code $exitCode.");
        }
    }

    public function debug(): string
    {
        return $this->commandString();
    }

    private function commandString(): string
    {
        return $this->preamble()
            .$this->normalFlags()
            .$this->booleanFlags()
            .$this->markdownFlag()
            .$this->signatureFlag()
            .$this->headersFlag()
            .$this->encryptionModeFlag()
            .$this->filesFlag();
    }

    private function preamble(): string
    {
        // printf, not echo: /bin/sh's echo interprets backslashes on macOS ("\c" cuts the body off there).
        return "printf '%s\\n' ".$this->escapeArg($this->body).' | $HOME/bin/emate mailto';
    }

    private function normalFlags(): string
    {
        $flags = [
            ['value' => $this->to, 'flag' => '--to'],
            ['value' => $this->cc, 'flag' => '--cc'],
            ['value' => $this->bcc, 'flag' => '--bcc'],
            ['value' => $this->subject, 'flag' => '--subject'],
            ['value' => $this->from, 'flag' => '--from'],
            ['value' => $this->replyTo, 'flag' => '--replyto'],
        ];

        return implode('', array_map(
            fn (array $input) => $this->buildConsoleStatement($input['value'], $input['flag']),
            $flags,
        ));
    }

    private function filesFlag(): string
    {
        $files = array_filter(
            $this->convert($this->files),
            fn (string $file) => mb_strlen($file) > 0,
        );

        if ($files === []) {
            return '';
        }

        return ' --'.implode('', array_map(
            fn (string $file) => ' '.$this->escapeArg($file),
            $files,
        ));
    }

    private function booleanFlags(): string
    {
        $flags = [
            ['value' => $this->sendNow, 'truthy_flag' => ' --send-now', 'falsy_flag' => ''],
            ['value' => $this->encrypt, 'truthy_flag' => ' --encrypt', 'falsy_flag' => ' --noencrypt'],
            ['value' => $this->sign, 'truthy_flag' => ' --sign', 'falsy_flag' => ' --nosign'],
        ];

        return implode('', array_map(
            fn (array $value) => $this->isTruthy($value['value']) ? $value['truthy_flag'] : $value['falsy_flag'],
            $flags,
        ));
    }

    private function markdownFlag(): string
    {
        return $this->isTruthy($this->markdown) ? " --markup 'markdown'" : '';
    }

    private function signatureFlag(): string
    {
        return mb_strlen($this->signature) > 0 ? ' --signature '.$this->escapeArg($this->signature) : '';
    }

    private function headersFlag(): string
    {
        return implode('', array_map(
            fn (string $header) => ' --header '.$this->escapeArg($header),
            $this->headers,
        ));
    }

    private function encryptionModeFlag(): string
    {
        return $this->isTruthy($this->encrypt) || $this->isTruthy($this->sign) ? " --{$this->encryptionMode->value}" : '';
    }

    /**
     * A flag is on for true and for the strings "yes", "true", "on" and "1" (any case).
     * Every other value, such as "no", "false", "0" or an empty string, leaves it off.
     */
    private function isTruthy(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return is_scalar($value) && filter_var(trim((string) $value), FILTER_VALIDATE_BOOL);
    }

    /**
     * A line break in a header or the subject could add further headers to the mail.
     *
     * @throws InvalidArgumentException
     */
    private function assertSingleLine(string $value, string $what): void
    {
        if (preg_match('/[\r\n]/', $value) === 1) {
            throw new InvalidArgumentException("The $what must not contain line breaks.");
        }
    }

    /**
     * @throws InvalidArgumentException
     */
    private function resolveEncryptionMode(EncryptionMode|string $mode): EncryptionMode
    {
        if ($mode instanceof EncryptionMode) {
            return $mode;
        }

        $normalized = mb_strtolower($mode);

        if ($normalized === 'mime') {
            $normalized = 'smime';
        }

        return EncryptionMode::tryFrom($normalized)
            ?? throw new InvalidArgumentException('Invalid encryption mode. Possible values are: openpgp, smime');
    }

    private function buildConsoleStatement(mixed $address, string $kind): string
    {
        if ($kind === '--from' && $address instanceof Address) {
            $address = $address->getAddress();
        }

        $parts = $this->convert($address);

        return implode('', array_map(
            fn (string $address) => mb_strlen($address) > 0 ? implode('', [' ', $kind, ' ']).$this->escapeArg($address) : '',
            $parts,
        ));
    }

    /**
     * @throws InvalidArgumentException
     */
    private function convert(mixed $value): array
    {
        return $this->splitString(match (true) {
            $value instanceof Address => $value->toString(),
            is_string($value), is_array($value) => $this->checkForAddress($value),
            default => throw new InvalidArgumentException('Invalid format.'),
        });
    }

    /**
     * @param  array<Address|string>|string  $value
     */
    private function checkForAddress(array|string $value): string
    {
        $values = is_array($value) ? $value : [$value];

        return implode(PHP_EOL, array_map(function (Address|string $address): string {
            if ($address instanceof Address) {
                return $address->toString();
            }

            $lines = $this->splitString($address);

            return implode(PHP_EOL, array_map(function (string $line): string {
                preg_match('/"?([^"]+)"? <(.+)>/', $line, $match);

                if ($match) {
                    $name = $match[1];
                    $mailAddress = $match[2];

                    return "\"$name\" <$mailAddress>";
                }

                return $line;
            }, $lines));
        }, $values));
    }

    private function splitString(string $string): array
    {
        return explode(PHP_EOL, $string);
    }

    /**
     * UTF-8 safe shell argument escaping.
     *
     * PHP's escapeshellarg() strips non-ASCII characters (e.g. umlauts)
     * when the LC_CTYPE locale is set to "C" or "POSIX". This is the
     * default on most Docker containers and macOS.
     *
     * Instead of relying on locale settings, this method implements the
     * same single-quote wrapping that escapeshellarg() uses on Unix,
     * without the locale-dependent character stripping.
     */
    private function escapeArg(string $argument): string
    {
        return "'".str_replace("'", "'\\''", $argument)."'";
    }
}
