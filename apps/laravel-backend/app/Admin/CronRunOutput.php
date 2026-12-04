<?php

namespace App\Admin;

use Symfony\Component\Console\Output\Output;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class CronRunOutput extends Output
{
    private const MAX_BYTES = 8192;
    private const COUNTERS = ['sent', 'retried', 'failed', 'completed', 'queued', 'organizations', 'closed', 'synced'];
    private const MESSAGES = [
        'Publishing is already running.',
        'The orchestrator is already running.',
        'The email sender is already running.',
        'Workflow sweep requested.',
        'OAuth expiry digest sent.',
        'No OAuth expiry digest was sent.',
        'Use a limit of 1 to 20 jobs and a time budget of 1 to 60 seconds.',
        'Use a limit of 1 to 500 jobs and a time budget of 1 to 60 seconds.',
        'Use a limit of 1 to 200 steps and a time budget of 1 to 300 seconds.',
        'Use a limit of 1 to 1000 emails and a time budget of 1 to 300 seconds.',
        'Use a limit of 1 to 500 clippings.',
        'Use a retention of 1 to 3650 days.',
    ];
    private string $output = '';
    private int $withheld = 0;
    private bool $truncated = false;
    private ?string $exceptionType = null;

    public function __construct(private OutputInterface $console)
    {
        parent::__construct($console->getVerbosity(), $console->isDecorated(), $console->getFormatter());
    }

    public function failure(Throwable $exception): void
    {
        $name = class_basename($exception);
        $this->exceptionType = preg_match('/\A[A-Za-z][A-Za-z0-9_]{0,119}\z/', $name) ? $name : 'Exception';
    }

    public function capture(): array
    {
        return [
            'output' => rtrim($this->output, "\n"),
            'withheld_lines' => $this->withheld,
            'truncated' => $this->truncated,
            'exception_type' => $this->exceptionType,
        ];
    }

    protected function doWrite(string $message, bool $newline): void
    {
        $this->console->write($message, $newline, self::OUTPUT_RAW | self::VERBOSITY_QUIET);
        if (! $newline || strlen($message) > self::MAX_BYTES || str_contains($message, "\r") || str_contains($message, "\n")) {
            if (trim($message) !== '') {
                $this->withheld++;
            }
            return;
        }

        $line = trim(preg_replace('/\x1b\[[0-9;]*m/', '', $message) ?? '');
        if ($line === '') {
            return;
        }
        $safe = $this->safeLine($line);
        if ($safe === null) {
            $this->withheld++;
        } elseif (strlen($this->output) + strlen($safe) + 1 > self::MAX_BYTES) {
            $this->truncated = true;
        } else {
            $this->output .= $safe."\n";
        }
    }

    private function safeLine(string $line): ?string
    {
        if (in_array($line, self::MESSAGES, true)) {
            return $line;
        }
        if (str_starts_with($line, '{')) {
            $counters = json_decode($line, true);
            if (is_array($counters) && $counters !== []
                && array_diff(array_keys($counters), self::COUNTERS) === []
                && array_filter($counters, fn ($value) => ! is_int($value) || $value < 0) === []) {
                return implode(', ', array_map(fn (string $key, int $value) => "$key: $value", array_keys($counters), $counters));
            }
        }
        if (preg_match('/\A[^\s@:]+@[^\s@:]+: synced (\d{1,10}) messages\z/', $line, $matches)) {
            return 'Gmail messages synced: '.$matches[1];
        }
        $uuid = '[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}';
        if (preg_match('/\A('.$uuid.') (published|failed|retry|skipped|requires reconnecting to Twitch\.|could not be validated by Twitch\.)\z/', $line)) {
            return $line;
        }
        if (preg_match('/\A('.$uuid.') \S+ (unknown|failed|completed|continued|retried|deferred|lost|rescheduled|retry|waiting)\z/', $line, $matches)) {
            return 'Workflow '.$matches[1].' '.$matches[2];
        }

        return null;
    }
}
