<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Service\Log;

use Doctrine\ORM\EntityManagerInterface;
use MauticPlugin\MauticMaisaMirrorBundle\Entity\EventLogEntry;
use MauticPlugin\MauticMaisaMirrorBundle\Entity\EventLogEntryRepository;
use Psr\Log\LoggerInterface;

/**
 * Writes the step-by-step log of the "Log" tab. A failure to write is logged and goes no further: the log is a view, it must
 * never break a send or a job. Callers pass ids, statuses and short reasons; the Mirror's answers go in $response, whole.
 * Personal data and secrets are masked here, in the note and in the answer (see mask()).
 */
class EventLog
{
    /** JSON keys whose whole value is masked (any depth, any case). */
    private const SECRET_KEYS = 'token|access[_-]?token|refresh[_-]?token|authorization|api[_-]?key|apikey|secret|password|senha|bearer|x-api-key';
    private const PHONE_KEYS  = 'phone|telefone|celular|whatsapp|mobile|msisdn|fone';
    private const NAME_KEYS   = 'name|nome|first[_-]?name|last[_-]?name|full[_-]?name|contact[_-]?name|sobrenome';

    public function __construct(
        private EntityManagerInterface $em,
        private LoggerInterface $logger,
        private string $cacheDir = '',
    ) {
    }

    public function info(string $source, string $step, ?int $contactId = null, ?string $messageId = null, ?string $message = null, ?string $response = null): void
    {
        $this->write($source, $step, EventLogEntry::LEVEL_INFO, $contactId, $messageId, $message, $response);
    }

    public function error(string $source, string $step, ?int $contactId = null, ?string $messageId = null, ?string $message = null, ?string $response = null): void
    {
        $this->write($source, $step, EventLogEntry::LEVEL_ERROR, $contactId, $messageId, $message, $response);
    }

    private function write(string $source, string $step, string $level, ?int $contactId, ?string $messageId, ?string $message, ?string $response): void
    {
        try {
            /** @var EventLogEntryRepository $repo */
            $repo = $this->em->getRepository(EventLogEntry::class);
            $repo->record(new \DateTimeImmutable(), $source, $step, $level, $contactId, $messageId, null === $message ? null : self::mask($message), null === $response ? null : self::mask($response), $this->cacheDir);
        } catch (\Throwable $e) {
            $this->logger->error('MauticMaisaMirror: event log not written: '.$e->getMessage());
        }
    }

    /**
     * Same as info()/error() for a caller that may have no log (a service built without it): does nothing then.
     */
    public static function note(?self $log, string $source, string $step, ?int $contactId = null, ?string $messageId = null, ?string $message = null, bool $error = false, ?string $response = null): void
    {
        if (null === $log) {
            return;
        }

        $error ? $log->error($source, $step, $contactId, $messageId, $message, $response) : $log->info($source, $step, $contactId, $messageId, $message, $response);
    }

    /**
     * Masks what must not stay in a log: URLs, e-mail addresses, phone numbers, tokens and the value of name, phone and secret keys of a JSON answer.
     * Ids, statuses and sort keys stay (they are what the log is read for).
     */
    public static function mask(string $text): string
    {
        // values of known keys, in JSON ("key": "value" or "key": 123)
        $text = preg_replace('/("(?:'.self::SECRET_KEYS.')"\s*:\s*)("(?:[^"\\\\]|\\\\.)*"|[^,}\]\s]+)/i', '$1"[token]"', $text) ?? $text;
        $text = preg_replace('/("(?:'.self::PHONE_KEYS.')"\s*:\s*)("(?:[^"\\\\]|\\\\.)*"|[^,}\]\s]+)/i', '$1"[phone]"', $text) ?? $text;
        $text = preg_replace('/("(?:'.self::NAME_KEYS.')"\s*:\s*)("(?:[^"\\\\]|\\\\.)*")/i', '$1"[name]"', $text) ?? $text;

        $patterns = [
            '#https?://[^\s"\'<>\\\\]+#i'                       => '[url]',
            '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i'        => '[email]',
            '/\bBearer\s+[A-Za-z0-9._~+\/=\-]+/i'               => 'Bearer [token]',
            '/\beyJ[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]*/' => '[token]', // JWT
            '/\+\d[\d\s().\-]{7,}\d/'                            => '[phone]',
            '/\(\d{2}\)\s?\d{4,5}[\s.\-]?\d{4}/'                 => '[phone]',
            '/\b\d{2,3}[\s.\-]\d{4,5}[\s.\-]\d{4}\b/'            => '[phone]',
            '/\b55\d{10,11}\b/'                                  => '[phone]',
        ];

        return preg_replace(array_keys($patterns), array_values($patterns), $text) ?? $text;
    }
}
