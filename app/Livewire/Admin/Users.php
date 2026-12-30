<?php

namespace App\Livewire\Admin;

use App\Mail\WelcomeApproved;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class Users extends Component
{
    use WithPagination;

    #[Url]
    public string $search    = '';

    #[Url]
    public string $filter    = 'all'; // all | pending | approved | deactivated | rejected

    public ?string $flash    = null;
    public string $flashType = 'success'; // success | error

    public function mount(): void
    {
        // Old links to the removed "Disabled" filter.
        if ($this->filter === 'disabled') {
            $this->filter = 'deactivated';
        }
    }

    // ──────────────────────────────────────────────────────────────
    //  Query
    // ──────────────────────────────────────────────────────────────
    #[Computed]
    public function users()
    {
        return User::where('is_admin', false)
            ->when($this->search, fn ($q) =>
                $q->where(fn ($q) =>
                    $q->where('name',         'like', "%{$this->search}%")
                      ->orWhere('email',        'like', "%{$this->search}%")
                      ->orWhere('organization', 'like', "%{$this->search}%")
                )
            )
            ->when($this->filter !== 'all', fn ($q) =>
                // Accounts disabled before Disable and Deactivate were merged
                // keep that status in the database but count as deactivated.
                $this->filter === 'deactivated'
                    ? $q->whereIn('status', ['deactivated', 'disabled'])
                    : $q->where('status', $this->filter)
            )
            ->latest()
            ->paginate(15);
    }

    // ──────────────────────────────────────────────────────────────
    //  Status actions
    // ──────────────────────────────────────────────────────────────
    public function approve(int $userId): void
    {
        $user = User::whereNot('is_admin', true)->findOrFail($userId);
        $user->update([
            'status'            => 'approved',
            'email_verified_at' => $user->email_verified_at ?? now(),
        ]);

        try {
            Mail::to($user->email)->send(
                new WelcomeApproved($user, config('app.download_url', '#'))
            );
            $this->setFlash("✓ {$user->name} approved — welcome email sent.");
        } catch (\Throwable $e) {
            report($e);
            $this->setFlash("✓ {$user->name} approved, but the welcome email could not be sent.", 'error');
        }
    }

    public function enable(int $userId): void
    {
        $user = User::whereNot('is_admin', true)->findOrFail($userId);
        $user->update(['status' => 'approved']);
        $this->setFlash("✓ {$user->name} has been re-activated.");
    }

    public function deactivate(int $userId): void
    {
        $user = User::whereNot('is_admin', true)->findOrFail($userId);
        $user->update(['status' => 'deactivated']);
        $user->revokeAllTokens();
        $this->setFlash("{$user->name}'s account has been deactivated.", 'error');
    }

    // ──────────────────────────────────────────────────────────────
    //  Helpers
    // ──────────────────────────────────────────────────────────────
    private function setFlash(string $msg, string $type = 'success'): void
    {
        $this->flash     = $msg;
        $this->flashType = $type;
    }

    public function updatingSearch(): void { $this->resetPage(); }
    public function updatingFilter(): void { $this->resetPage(); }

    public function render()
    {
        return view('livewire.admin.users')
            ->layout('layouts.admin', ['title' => 'Users']);
    }
}
