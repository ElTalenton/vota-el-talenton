<?php

namespace App\Voting\Context;

use Illuminate\Http\Request;

final readonly class RouteVotingContext
{
    public function __construct(private Request $request) {}

    public function current(): VotingContext
    {
        return $this->request->routeIs('beta.*')
            ? VotingContext::beta()
            : VotingContext::real();
    }
}
