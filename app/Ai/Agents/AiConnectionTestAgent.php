<?php

namespace App\Ai\Agents;

use App\Ai\Support\RoutesOpenRouterRequests;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasProviderOptions;
use Laravel\Ai\Promptable;

class AiConnectionTestAgent implements Agent, HasProviderOptions
{
    use Promptable;
    use RoutesOpenRouterRequests;

    public function instructions(): string
    {
        return 'You are a connectivity test assistant. Reply briefly with OK.';
    }
}
