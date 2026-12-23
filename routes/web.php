<?php

use App\Http\Controllers\Admin\RegistrationExportController;
use App\Http\Controllers\Admin\VoteExportController;
use App\Http\Middleware\BetaResponseHeaders;
use App\Livewire\Admin\BetaDashboard;
use App\Livewire\Admin\Dashboard;
use App\Livewire\Admin\RegistrationsPanel;
use App\Livewire\HomePage;
use App\Livewire\ProjectPage;
use App\Livewire\VotePage;
use Illuminate\Support\Facades\Route;

Route::get('/', HomePage::class)->name('home');
Route::get('/proyectos/{project:slug}', ProjectPage::class)->name('projects.show');
Route::get('/votar', VotePage::class)->name('vote');
Route::view('/aviso-legal', 'pages.legal.notice')->name('legal.notice');
Route::view('/politica-privacidad', 'pages.legal.privacy')->name('legal.privacy');
Route::view('/politica-cookies', 'pages.legal.cookies')->name('legal.cookies');

Route::middleware(['auth', 'can:operate-voting', BetaResponseHeaders::class])
    ->prefix('beta')
    ->name('beta.')
    ->group(function (): void {
        Route::get('/', HomePage::class)->name('home');
        Route::get('/proyectos/{project:slug}', ProjectPage::class)->name('projects.show');
        Route::get('/votar', VotePage::class)->name('vote');
    });

Route::middleware(['auth', 'can:access-admin'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function (): void {
        Route::get('/', Dashboard::class)->name('dashboard');
        Route::get('/beta', BetaDashboard::class)
            ->middleware(['can:operate-voting', BetaResponseHeaders::class])
            ->name('beta');
        Route::get('/inscripciones', RegistrationsPanel::class)->middleware('can:operate-voting')->name('registrations');
        Route::post('/votos/exportar', VoteExportController::class)->name('votes.export');
        Route::post('/inscripciones/exportar', RegistrationExportController::class)->middleware('can:operate-voting')->name('registrations.export');
    });

require __DIR__.'/settings.php';
