<?php

namespace Tests\Support\Fakes;

use Illuminate\Console\Command;

class FakeConsoleCommand extends Command
{
    public array $infoMessages = [];
    public array $warnMessages = [];
    public array $errorMessages = [];
    public array $lines = [];
    public array $questions = [];

    /**
     * @var array<int,bool>
     */
    private array $confirmResponses;

    public function __construct(array $confirmResponses = [])
    {
        parent::__construct();
        $this->confirmResponses = $confirmResponses;
    }

    public function info($string, $verbosity = null)
    {
        $this->infoMessages[] = $string;
    }

    public function warn($string, $verbosity = null)
    {
        $this->warnMessages[] = $string;
    }

    public function error($string, $verbosity = null)
    {
        $this->errorMessages[] = $string;
    }

    public function line($string, $style = null, $verbosity = null)
    {
        $this->lines[] = $string;
    }

    public function newLine($count = 1)
    {
        for ($i = 0; $i < $count; $i++) {
            $this->line('');
        }
    }

    public function confirm($question, $default = false)
    {
        $this->questions[] = $question;
        if (empty($this->confirmResponses)) {
            return $default;
        }
        return array_shift($this->confirmResponses);
    }
}
