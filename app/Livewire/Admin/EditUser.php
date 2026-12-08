<?php

namespace App\Livewire\Admin;

use App\Models\User;
use Livewire\Component;

class EditUser extends Component
{
    public User $user;

    public string $name         = '';
    public string $organization = '';
    public string $designation  = '';
    public string $linkedin_url = '';

    protected function rules(): array
    {
        return [
            'name'         => ['required', 'string', 'max:100'],
            'organization' => ['nullable', 'string', 'max:150'],
            'designation'  => ['nullable', 'string', 'max:100'],
            'linkedin_url' => ['nullable', 'string', 'max:255', 'regex:'.\App\Services\RegistrationService::LINKEDIN_PATTERN],
        ];
    }

    public function mount(int $id): void
    {
        $this->user = User::whereNot('is_admin', true)->findOrFail($id);

        $this->name         = $this->user->name;
        $this->organization = $this->user->organization ?? '';
        $this->designation  = $this->user->designation  ?? '';
        $this->linkedin_url = $this->user->linkedin_url ?? '';
    }

    public function save(): void
    {
        $this->linkedin_url = (string) \App\Services\RegistrationService::normaliseLinkedin($this->linkedin_url);
        $this->validate(messages: ['linkedin_url.regex' => 'Enter a LinkedIn profile URL, like https://www.linkedin.com/in/your-name.']);

        $this->user->update([
            'name'         => $this->name,
            'organization' => $this->organization,
            'designation'  => $this->designation,
            'linkedin_url' => $this->linkedin_url ?: null,
        ]);

        session()->flash('flash', "✓ {$this->user->name}'s profile updated.");

        $this->redirect(route('admin.users'), navigate: true);
    }

    public function render()
    {
        return view('livewire.admin.edit-user')
            ->layout('layouts.admin', ['title' => 'Edit User']);
    }
}
