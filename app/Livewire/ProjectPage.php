<?php

namespace App\Livewire;

use App\Enums\VotingWindowStatus;
use App\Models\Project;
use App\Models\VotingWindow;
use App\Support\PublicMediaUrl;
use App\Support\PublicProjectUrl;
use App\Voting\Context\RouteVotingContext;
use App\Voting\Context\VotingContext;
use App\Voting\Window\VotingWindowService;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

class ProjectPage extends Component
{
    #[Locked]
    public Project $project;

    #[Locked]
    public string $votingContext = VotingContext::REAL;

    public function mount(Project $project, RouteVotingContext $contextResolver): void
    {
        $this->project = $project;
        $this->votingContext = $contextResolver->current()->key;
        $this->refreshPublishedProject();
    }

    public function hydrate(): void
    {
        $this->refreshPublishedProject();
    }

    public function render(VotingWindowService $windowService): View
    {
        $context = VotingContext::fromKey($this->votingContext);
        $showVoteAction = true;

        try {
            $window = VotingWindow::query()
                ->where('event_key', $context->eventKey)
                ->first();
            $showVoteAction = $windowService->status($window) !== VotingWindowStatus::Closed;
        } catch (\Throwable) {
            $showVoteAction = false;
        }

        return view('livewire.project-page', [
            'logoUrl' => PublicMediaUrl::resolve($this->project->logo_path),
            'imageUrl' => PublicMediaUrl::resolve($this->project->image_path),
            'externalUrl' => $this->validatedExternalUrl(),
            'videoEmbedUrl' => $this->validatedYoutubeEmbedUrl(),
            'voteUrl' => $context->isBeta()
                ? '/beta'.PublicProjectUrl::vote($this->project->slug)
                : PublicProjectUrl::vote($this->project->slug),
            'projectsUrl' => $context->isBeta() ? '/beta/#proyectos' : '/#proyectos',
            'showVoteAction' => $showVoteAction,
            'isBeta' => $context->isBeta(),
        ])->layout('components.layouts.public', [
            'title' => $this->project->project_name.' | El Talentón 2026',
            'description' => $this->project->project_name.', del equipo '.$this->project->team_name.', candidatura de El Talentón 2026.',
            'beta' => $context->isBeta(),
        ]);
    }

    /**
     * Only ever render an external CTA link for a value that is genuinely an
     * absolute http(s) URL — content editors supply this field, so it must
     * not be trusted to produce arbitrary markup or a javascript:/data: URI.
     */
    private function validatedExternalUrl(): ?string
    {
        $url = $this->project->external_url;

        if (! is_string($url) || $url === '') {
            return null;
        }

        if (! filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }

        return in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true) ? $url : null;
    }

    /**
     * Only ever embed a pitch video for a `video_url` that is genuinely a
     * YouTube watch/short/embed link on a real YouTube host — matched by
     * exact host equality, never by substring, so a lookalike host such as
     * "youtube.com.evil.example" is rejected rather than embedded. The
     * extracted ID is validated against YouTube's own 11-character format
     * before it is ever concatenated into the returned URL.
     */
    private function validatedYoutubeEmbedUrl(): ?string
    {
        $url = $this->project->video_url;

        if (! is_string($url) || $url === '' || ! filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }

        if (! in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)) {
            return null;
        }

        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $path = (string) parse_url($url, PHP_URL_PATH);
        $id = null;

        if (in_array($host, ['youtube.com', 'www.youtube.com', 'm.youtube.com'], true)) {
            if (str_starts_with($path, '/watch')) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
                $id = $query['v'] ?? null;
            } elseif (str_starts_with($path, '/embed/')) {
                $id = substr($path, strlen('/embed/'));
            }
        } elseif (in_array($host, ['youtu.be', 'www.youtu.be'], true)) {
            $id = ltrim($path, '/');
        }

        if (! is_string($id) || ! preg_match('/^[A-Za-z0-9_-]{11}$/', $id)) {
            return null;
        }

        return "https://www.youtube-nocookie.com/embed/{$id}";
    }

    private function refreshPublishedProject(): void
    {
        $project = Project::query()
            ->published()
            ->find($this->project->getKey());

        abort_unless($project instanceof Project, 404);

        $this->project = $project->load([
            'members' => fn ($query) => $query->orderBy('position'),
        ]);
    }
}
