<?php

namespace App\Modules\Connectors\Services;

use App\Modules\Connectors\Result;
use App\Modules\Connectors\ServiceAdapter;
use App\Support\Problem;
use App\Support\SafeUrl;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/** The company's own mailbox or mail service. Buyers then get email from the company's address. */
class Smtp extends ServiceAdapter
{
    public static function code(): string
    {
        return 'smtp';
    }

    public static function fields(): array
    {
        return [
            ['key' => 'host', 'label' => 'Mail server', 'type' => 'text', 'required' => true, 'help' => 'For example smtp.gmail.com, smtp.zoho.in or smtp.office365.com'],
            ['key' => 'port', 'label' => 'Port', 'type' => 'select', 'required' => true, 'options' => ['587' => '587 (usual)', '465' => '465', '2525' => '2525']],
            ['key' => 'username', 'label' => 'User name', 'type' => 'text', 'required' => true, 'help' => 'Mostly your full email address'],
            ['key' => 'password', 'label' => 'Password', 'type' => 'password', 'required' => true, 'help' => 'Gmail and Zoho need an app password, not your normal one.'],
            ['key' => 'from', 'label' => 'Send from', 'type' => 'text', 'required' => true, 'help' => 'The address that buyers see, for example orders@your-store.com'],
        ];
    }

    protected function transport(): EsmtpTransport
    {
        $host = strtolower(trim($this->credential('host')));
        if (! preg_match('/^[a-z0-9.-]+$/', $host)) {
            throw Problem::invalid('credentials.host', 'Write the mail server as smtp.example.com.');
        }
        $port = (int) $this->credential('port');
        // The connection goes to the checked address, and the certificate must be the one of the name. A password is never sent without encryption.
        $t = new EsmtpTransport(SafeUrl::host($host, 'credentials.host'), $port, $port === 465);
        $t->setRequireTls($port !== 465)->setUsername($this->credential('username'))->setPassword($this->credential('password'));
        $t->getStream()->setTimeout(15)->setStreamOptions(['ssl' => ['peer_name' => $host, 'verify_peer' => true, 'verify_peer_name' => true]]);

        return $t;
    }

    private static function why(TransportExceptionInterface $e): Result
    {
        return match (true) {
            $e->getCode() === 535 || str_contains($e->getMessage(), '535') => Result::refused('login_failed', 'The mail server did not accept the user name or password. Gmail and Zoho need an app password.'),
            $e instanceof UnexpectedResponseException || $e->getCode() >= 400 => Result::refused('refused', 'The mail server said no: '.mb_scrub(mb_substr($e->getMessage(), 0, 200))),
            default => Result::refused('no_connection', 'The mail server could not be reached, or it offers no encryption. Check the server and the port.'),
        };
    }

    public function check(): Result
    {
        if (! filter_var($this->credential('from'), FILTER_VALIDATE_EMAIL)) {
            return Result::refused('bad_address', 'Send from must be one email address.');
        }
        $t = $this->transport();
        try {
            // Signs in and leaves. No email is sent.
            $t->start();
            $t->stop();
        } catch (TransportExceptionInterface $e) {
            return self::why($e);
        }

        return Result::ok();
    }

    /** One plain email. data: {message_id} */
    public function mail(string $to, string $subject, string $body, string $name): Result
    {
        try {
            $sent = $this->transport()->send((new Email)->from(new Address($this->credential('from'), $name))->to($to)->subject($subject)->text($body));
        } catch (TransportExceptionInterface $e) {
            return str_contains($e->getMessage(), '535') ? self::why($e) : Result::refused('not_sent', 'The mail server did not take the email: '.mb_scrub(mb_substr($e->getMessage(), 0, 200)));
        }

        return Result::ok(['message_id' => $sent?->getMessageId()]);
    }

    public static function webhookHelp(): string
    {
        return '';
    }
}
