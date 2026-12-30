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
    public string $filter    = 'all'; // all | pending | approved | disabled | deactivated | rejected

    public ?string $flash    = null;
    public string $flashType = 'success'; // success | error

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
                $q->where('status', $this->filter)
            )
            ->latest()
            ->paginate(15);
    }

    // ──────────────────────────────────────────────────────────────
    //  Status actions
    // ──────────────────────────────────────────────────────────────
    public function approve(int $userId): void
    {
        $user = $this->userForAction($userId, ['pending']);
        if (! $user) {
            return;
        }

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

    /** Temporary: an admin can re-enable the account. */
    public function disable(int $userId): void
    {
        $user = $this->userForAction($userId, ['approved']);
        if (! $user) {
            return;
        }

        $user->update(['status' => 'disabled']);
        $user->revokeAllTokens();
        $this->setFlash("{$user->name} has been temporarily disabled.", 'error');
    }

    public function enable(int $userId): void
    {
        $user = $this->userForAction($userId, ['disabled', 'rejected']);
        if (! $user) {
            return;
        }

        $user->update(['status' => 'approved']);
        $this->setFlash("✓ {$user->name} has been re-enabled.");
    }

    /** Permanent: no action leads out of "deactivated". The record and usage history stay. */
    public function deactivate(int $userId): void
    {
        $user = $this->userForAction($userId, ['pending', 'approved', 'disabled']);
        if (! $user) {
            return;
        }

        $user->update(['status' => 'deactivated']);
        $user->revokeAllTokens();
        $this->setFlash("{$user->name}'s account has been permanently closed.", 'error');
    }

    // ──────────────────────────────────────────────────────────────
    //  Helpers
    // ──────────────────────────────────────────────────────────────
    /**
     * The user, if their current status allows the action. The buttons already
     * follow these rules; this covers stale pages and hand-made requests.
     */
    private function userForAction(int $userId, array $allowedStatuses): ?User
    {
        $user = User::whereNot('is_admin', true)->findOrFail($userId);

        if (in_array($user->status, $allowedStatuses, true)) {
            return $user;
        }

        $this->setFlash($user->status === 'deactivated'
            ? "{$user->name}'s account is permanently closed and cannot be changed."
            : "{$user->name} is {$user->status}, so that action is not available.", 'error');

        return null;
    }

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
