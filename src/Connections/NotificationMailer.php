<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Connections;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\View\Factory;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\MailManager;
use Illuminate\Mail\Message;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

final class NotificationMailer
{
    public function __construct(private MailManager $mail, private Factory $views, private Dispatcher $events)
    {
    }

    public function send(#[\SensitiveParameter] array $smtp, array $recipients, string $subject, string $body): bool
    {
        try {
            $host = $smtp['host'];
            if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
                $host = '['.$host.']';
            }

            $transport = $this->mail->createSymfonyTransport([
                'transport' => 'smtp',
                'host' => $host,
                'port' => $smtp['port'],
                'scheme' => $smtp['scheme'],
                'encryption' => 'tls',
                'username' => $smtp['username'],
                'password' => $smtp['password'],
                'timeout' => 10,
            ]);
            $mailer = new Mailer('kaspi-pay-notifications', $this->views, $transport, $this->events);
            $mailer->alwaysFrom($smtp['from_address'], $smtp['from_name']);

            return $mailer->raw($body, static fn (Message $message) => $message->to($recipients)->subject($subject)) !== null;
        } catch (TransportExceptionInterface) {
            return false;
        }
    }
}
