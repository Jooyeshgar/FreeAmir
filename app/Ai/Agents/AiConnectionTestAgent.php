<?php

namespace App\Ai\Agents;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;

class AiConnectionTestAgent implements Agent
{
    use Promptable;

    public function instructions(): string
    {
        return 'You are a connectivity test assistant. Reply briefly with OK.';
    }
}
