<?php

namespace Wardtech\Connector\Mail;

use Throwable;

/**
 * Watches this process's outgoing mail and spots messages that never sent.
 *
 * Laravel has no "message failed" event: a failed send throws out of the mailer
 * after MessageSending and before MessageSent. So every MessageSending opens an
 * in-flight entry, MessageSent closes the newest one, and whatever is still open
 * at a checkpoint (the next send, a reported transport exception, the end of a
 * job or request) is a failure. The error text is attached from the exception
 * when one is reported or a queued job throws; otherwise a generic one is used.
 */
class MailMonitor
{
    public const RECIPIENT_LIMIT = 100;

    public const UNCONFIRMED_ERROR = 'The mailer did not confirm the message was sent.';

    protected MailReporter $reporter;

    /** @var array<int, array<string, mixed>> */
    protected array $inFlight = [];

    protected bool $hasUndelivered = false;

    public function __construct(MailReporter $reporter)
    {
        $this->reporter = $reporter;
    }

    /**
     * @param  object  $message  Symfony\Component\Mime\Email (Laravel 9+) or Swift_Message (7/8).
     * @param  array<string, mixed>  $data
     */
    public function sending($message, array $data = []): void
    {
        // Sends are synchronous, so anything still open when a new one starts has
        // already thrown; recording it now keeps a long-running command or worker
        // from holding failures until it exits.
        $this->settle();

        $recipients = $this->recipients($message);

        $this->inFlight[] = [
            'occurred_at' => now()->toIso8601String(),
            'recipients' => array_slice($recipients, 0, self::RECIPIENT_LIMIT),
            'recipient_count' => count($recipients),
            'subject' => $this->truncate($this->subject($message), 500),
            'error' => null,
            'smtp_host' => $this->smtpHost($data['mailer'] ?? null),
            'test' => false,
        ];
    }

    public function sent(): void
    {
        array_pop($this->inFlight);

        $this->reporter->recordSent();
    }

    /**
     * Attach an exception to whatever is in flight and settle it as failed.
     *
     * $mailOnly limits this to mailer transport exceptions, for sources (the log)
     * that see every exception the app reports, not just the one that broke a send.
     */
    public function failed(Throwable $e, bool $mailOnly = false): void
    {
        if ($this->inFlight === [] || ($mailOnly && ! $this->isTransportException($e))) {
            return;
        }

        foreach ($this->inFlight as $i => $failure) {
            if ($failure['error'] === null) {
                $this->inFlight[$i]['error'] = $this->truncate($e->getMessage(), 1000);
            }
        }

        $this->settle();
    }

    /** Record everything still in flight as failed. Storage only, no network. */
    public function settle(): void
    {
        if ($this->inFlight === []) {
            return;
        }

        $failures = array_map(function (array $failure) {
            $failure['error'] = $failure['error'] ?? self::UNCONFIRMED_ERROR;

            return $failure;
        }, $this->inFlight);

        $this->inFlight = [];
        $this->hasUndelivered = true;

        $this->reporter->recordFailures($failures);
    }

    /**
     * End of a request or job: settle, then post anything this process recorded.
     * Runs after the response has gone (terminating) or between jobs, so the
     * short HTTP call never sits in front of a user.
     */
    public function checkpoint(): void
    {
        $this->settle();

        if (! $this->hasUndelivered) {
            return;
        }

        $this->hasUndelivered = false;

        $this->reporter->deliverQuietly();
    }

    protected function isTransportException(Throwable $e): bool
    {
        return $e instanceof \Symfony\Component\Mailer\Exception\TransportExceptionInterface
            || $e instanceof \Swift_TransportException;
    }

    /** @return array<int, string> */
    protected function recipients($message): array
    {
        $addresses = [];

        foreach (['getTo', 'getCc', 'getBcc'] as $getter) {
            if (! method_exists($message, $getter)) {
                continue;
            }

            foreach ((array) $message->$getter() as $key => $value) {
                // Symfony returns Address objects; SwiftMailer returns [email => name].
                $address = is_object($value) && method_exists($value, 'getAddress')
                    ? $value->getAddress()
                    : (is_string($key) ? $key : (string) $value);

                $address = trim((string) $address);

                if ($address !== '') {
                    $addresses[] = $this->truncate($address, 255);
                }
            }
        }

        return array_values(array_unique($addresses));
    }

    protected function subject($message): ?string
    {
        return method_exists($message, 'getSubject') ? $message->getSubject() : null;
    }

    protected function smtpHost($mailer): ?string
    {
        $mailer = is_string($mailer) && $mailer !== '' ? $mailer : config('mail.default');
        $config = config("mail.mailers.{$mailer}", []);

        if (($config['transport'] ?? null) !== 'smtp' || blank($config['host'] ?? null)) {
            return null;
        }

        return $this->truncate((string) $config['host'], 255);
    }

    protected function truncate(?string $value, int $limit): ?string
    {
        if ($value === null) {
            return null;
        }

        return function_exists('mb_substr') ? mb_substr($value, 0, $limit) : substr($value, 0, $limit);
    }
}
