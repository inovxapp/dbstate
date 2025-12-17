<?php

namespace InovXapp\DBState\Internal;

use Illuminate\Console\Command;

/**
 * Centralizes console UX helpers to keep the output consistent.
 */
class ConsoleUx
{
    /**
     * Render an Artisan-styled heading (=== Title ===).
     */
    public static function heading(Command $io, string $title, string $level = 'info', string $emoji = '🔹'): void
    {
        $label = trim($title);
        $line = sprintf('=== %s ===', self::badge($emoji, $label));
        self::write($io, $line, $level);
    }

    /**
     * Render an indented bullet line (used for detailed lists).
     */
    public static function bullet(Command $io, string $message, string $level = 'line', string $prefix = '  • '): void
    {
        $text = $prefix . $message;
        $method = $level === 'line' ? 'line' : $level;
        self::write($io, $text, $method);
    }

    /**
     * Ask for confirmation using a normalized question format.
     */
    public static function confirm(Command $io, string $question, bool $default = true): bool
    {
        $normalized = self::normalizeQuestion($question);
        return $io->confirm($normalized, $default);
    }

    /**
     * Print a status line (emoji + message).
     */
    public static function status(Command $io, string $emoji, string $message, string $level = 'info'): void
    {
        self::write($io, self::badge($emoji, $message), $level);
    }

    /**
     * Render a structured summary block.
     * @param array<int,string> $lines
     */
    public static function summary(Command $io, array $lines, string $emoji = '🧾', string $level = 'info'): void
    {
        self::heading($io, 'Summary', $level, $emoji);
        foreach ($lines as $line) {
            self::bullet($io, $line, $level);
        }
    }

    /**
     * Insert blank lines to space out the output.
     */
    public static function spacer(Command $io, int $count = 1): void
    {
        if (method_exists($io, 'newLine')) {
            $io->newLine($count);
            return;
        }
        for ($i = 0; $i < $count; $i++) {
            $io->line('');
        }
    }

    /**
     * Format an emoji + message label with consistent spacing.
     */
    public static function badge(string $emoji, string $text): string
    {
        $cleanEmoji = rtrim($emoji);
        $message = ltrim($text);
        return sprintf('%s  %s', $cleanEmoji, $message);
    }

    private static function normalizeQuestion(string $question): string
    {
        $trimmed = trim($question);
        $trimmed = rtrim($trimmed, '.');
        if (!str_ends_with($trimmed, '?')) {
            $trimmed = rtrim($trimmed) . ' ?';
        }
        return $trimmed;
    }

    private static function write(Command $io, string $message, string $method): void
    {
        $method = $method ?: 'line';
        if (!method_exists($io, $method)) {
            $method = 'line';
        }
        $io->{$method}($message);
    }
}
