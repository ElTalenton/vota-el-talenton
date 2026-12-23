<?php

namespace App\Livewire\Admin;

use App\Voting\Context\VotingContext;
use Livewire\Attributes\Layout;

#[Layout('layouts.app', ['title' => 'Administración beta | El Talentón 2026'])]
class BetaDashboard extends Dashboard
{
    protected function context(): VotingContext
    {
        return VotingContext::beta();
    }
}
