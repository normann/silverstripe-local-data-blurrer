<?php

namespace Normann\LocalDataBlurrer\Support;

/**
 * Collects and prints progress for the task.
 */
class Reporter
{
    /** @var callable(string):void */
    private $writer;

    /** @var string[] */
    private array $warnings = [];

    public function __construct(callable $writer)
    {
        $this->writer = $writer;
    }

    public function heading(string $text): void
    {
        ($this->writer)('');
        ($this->writer)('== ' . $text);
    }

    public function line(string $text): void
    {
        ($this->writer)('   ' . $text);
    }

    public function notice(string $text): void
    {
        ($this->writer)('   - ' . $text);
    }

    public function warn(string $text): void
    {
        $this->warnings[] = $text;
        ($this->writer)('   ! WARNING: ' . $text);
    }

    public function error(string $text): void
    {
        ($this->writer)('');
        ($this->writer)('ERROR: ' . $text);
    }

    public function raw(string $text): void
    {
        ($this->writer)($text);
    }

    /**
     * @return string[]
     */
    public function warnings(): array
    {
        return $this->warnings;
    }
}
