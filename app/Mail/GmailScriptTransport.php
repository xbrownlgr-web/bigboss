<?php

namespace App\Mail;

use Illuminate\Support\Facades\Http;
use RuntimeException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\MessageConverter;

/**
 * Transport d'e-mails via Google Apps Script (HTTPS port 443).
 * Permet d'envoyer des e-mails depuis un simple compte Gmail gratuit,
 * sans Brevo, sans nom de domaine et sans SMTP bloqué sur Render.
 */
class GmailScriptTransport extends AbstractTransport
{
    public function __construct(
        private readonly string $webhookUrl,
        private readonly string $secret = '',
        private readonly string $fromName = 'BIG BOSS',
    ) {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        if (trim($this->webhookUrl) === '') {
            throw new RuntimeException('GMAIL_SCRIPT_URL manquant dans la configuration.');
        }

        $email = MessageConverter::toEmail($message->getOriginalMessage());
        $to = collect($email->getTo())->map(fn ($addr) => $addr->getAddress())->filter()->implode(',');

        if ($to === '') {
            return;
        }

        $payload = [
            'secret' => $this->secret,
            'to' => $to,
            'subject' => (string) ($email->getSubject() ?? ''),
            'html' => (string) ($email->getHtmlBody() ?? ''),
            'text' => (string) ($email->getTextBody() ?? ''),
            'name' => $this->fromName,
        ];

        $response = Http::asJson()
            ->acceptJson()
            ->timeout(20)
            ->post($this->webhookUrl, $payload);

        if (! $response->successful()) {
            throw new RuntimeException('GmailScript HTTP ' . $response->status() . ' : ' . mb_strimwidth($response->body(), 0, 200, '…'));
        }

        $json = $response->json();
        if (is_array($json) && array_key_exists('ok', $json) && ! $json['ok']) {
            throw new RuntimeException('GmailScript refusé : ' . (string) ($json['error'] ?? 'erreur inconnue'));
        }
    }

    public function __toString(): string
    {
        return 'gmail_script';
    }
}
