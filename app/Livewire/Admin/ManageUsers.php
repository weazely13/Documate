<?php

namespace App\Livewire\Admin;

use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Component;
use Livewire\WithPagination;

class ManageUsers extends Component
{
    use WithPagination;

    // Tabs: 'users' (accounts table) | 'org-roles' (organization/role manager). In the URL so the People tabs can link here.
    #[\Livewire\Attributes\Url(as: 'tab', except: 'users')]
    public string $activeTab = 'users';

    /** Accounts section: the accounts list or the verification periods (the two used to be separate pages). */
    #[\Livewire\Attributes\Url(as: 'view', except: 'accounts')]
    public string $section = 'accounts';

    public function setSection(string $section): void
    {
        $this->section = $section === 'verifications' ? 'verifications' : 'accounts';
    }

    public $search = '';
    public $roleFilter = '';
    public $statusFilter = '';
    public string $yearFilter = '';

    public ?int $selectedUserId = null;
    public $showModal = false;
    public $userPendingDeletion = null;
    public bool $showDeleteModal = false;

    protected $paginationTheme = 'tailwind';

    public function updatingSearch() { $this->resetPage(); }
    public function updatingRoleFilter() { $this->resetPage(); }
    public function updatingStatusFilter() { $this->resetPage(); }
    public function updatingYearFilter() { $this->resetPage(); }
    public bool $showRemoved = false;

    public function updatingShowRemoved() { $this->resetPage(); }

    /** The Filters pop-up's Reset: its own filters only; the search stays, as on Workflow review. */
    public function resetFilters(): void
    {
        $this->reset(['roleFilter', 'statusFilter', 'yearFilter', 'showRemoved']);
        $this->resetPage();
    }

    /** Which Users and Accounts Manager sidebar item is open, read from the page URL once. */
    public string $navKey = 'accounts';

    public function mount(): void
    {
        if ($this->activeTab !== 'org-roles') {
            // Accounts and Verifications are two sidebar items on this one page (?view=verifications).
            $this->section = request()->query('view') === 'verifications' ? 'verifications' : 'accounts';
            $this->navKey = $this->section;

            return;
        }

        $panel = (string) request()->query('panel', 'organizations');
        $this->navKey = $panel === 'signatories'
            ? 'sig-' . (string) request()->query('sig', 'people')
            : $panel;
    }

    public function setActiveTab(string $tab): void
    {
        $this->activeTab = in_array($tab, ['users', 'org-roles'], true) ? $tab : 'users';
    }

    public function restoreUser(int $userId): void
    {
        $user = User::onlyTrashed()->findOrFail($userId);
        $user->restore();
        session()->flash('message', $this->displayName($user) . ' was restored.');
    }

    public function confirmDelete(int $userId): void
    {
        $user = User::with('role')->findOrFail($userId);

        if ($user->id === auth()->id()) {
            session()->flash('message', 'You cannot delete your own account.');
            return;
        }

        if ($this->isAdmin($user)) {
            session()->flash('message', 'The administrator account cannot be deleted.');
            return;
        }

        // NEW
        if ($user->isSignatory()) {
            session()->flash('message', 'This user currently holds a signatory role. Reassign their signatory duties first.');
            return;
        }
        $open = \App\Models\StudentDocumentWorkspace::where('user_id', $user->id)
            ->whereIn('workflow_status', ['submitted', 'under_review', 'action_required', 'approved'])->count();
        if ($open > 0) {
            session()->flash('message', "This user has {$open} transaction(s) still in progress. Wait until they are completed or rejected before removing the account.");
            return;
        }

        $this->userPendingDeletion = $user;
        $this->showDeleteModal = true;
    }

    public function cancelDelete(): void
    {
        $this->showDeleteModal = false;
        $this->userPendingDeletion = null;
    }

    public function openModal($userId)
    {
        $this->selectedUserId = (int) $userId;
        $this->showModal = true;
    }

    public function closeModal()
    {
        $this->showModal = false;
        $this->selectedUserId = null;
    }
    public function deleteUser(): void
    {
        if (! $this->userPendingDeletion) {
            return;
        }

        $user = User::with('role')->find($this->userPendingDeletion->id);

        if (! $user) {
            $this->cancelDelete();
            session()->flash('message', 'User record was already removed.');

            return;
        }

        if ($user->id === auth()->id()) {
            $this->cancelDelete();
            session()->flash('message', 'You cannot delete your own account.');

            return;
        }

        if ($this->isAdmin($user)) {
            $this->cancelDelete();
            session()->flash('message', 'The administrator account cannot be deleted.');

            return;
        }
        $open = \App\Models\StudentDocumentWorkspace::where('user_id', $user->id)
            ->whereIn('workflow_status', ['submitted', 'under_review', 'action_required', 'approved'])
            ->count();

        if ($open > 0) {
            $this->cancelDelete();
            session()->flash('message', "This user has {$open} transaction(s) still in progress. Wait until they are completed or rejected before removing the account.");
            return;
        }

        $deletedName = $this->displayName($user);

        if ($this->selectedUserId === $user->id) {
            $this->closeModal();
        }

        $user->delete();
        $this->cancelDelete();
        $this->resetPageIfEmpty();

        session()->flash('message', $deletedName . ' was removed successfully.');
    }

    public function updateRole($userId, $roleId)
    {
        $user = User::with('role')->findOrFail($userId);
        $targetRole = Role::findOrFail($roleId);

        if ($user->id === auth()->id()) {
            session()->flash('message', 'You cannot change your own role.');
            return;
        }

        // The admin account itself can never be touched...
        if ($this->isAdmin($user)) {
            session()->flash('message', 'The administrator account cannot be modified.');
            return;
        }

        // ...and no other account may ever become the admin.
        if (Str::lower($targetRole->role_name) === 'admin') {
            session()->flash('message', 'Only one administrator account is allowed. You cannot assign the Admin role to another user.');
            return;
        }

        $user->role_id = $roleId;
        $user->save();

        session()->flash('message', 'Role updated.');
    }

    public function toggleStatus($userId)
    {
        $user = User::with('role')->findOrFail($userId);

        if ($user->id === auth()->id()) {
            session()->flash('message', 'You cannot disable your own account.');
            return;
        }

        if ($this->isAdmin($user)) {
            session()->flash('message', 'The administrator account cannot be modified.');
            return;
        }

        $user->account_status = $user->account_status === 'active' ? 'inactive' : 'active';
        $user->save();

        session()->flash('message', 'Status updated.');
    }

    protected function isAdmin(User $user): bool
    {
        return Str::lower((string) ($user->role->role_name ?? '')) === 'admin';
    }

    protected function isLastAdmin(User $user): bool
    {
        if (! $this->isAdmin($user)) {
            return false;
        }

        return User::query()
            ->whereHas('role', function ($query) {
                $query->where('role_name', 'Admin');
            })
            ->count() <= 1;
    }

    protected function displayName(User $user): string
    {
        return trim(preg_replace('/\s+/', ' ', implode(' ', array_filter([
            $user->first_name,
            $user->middle_name,
            $user->last_name,
        ])))) ?: ('User #' . $user->id);
    }

    protected function resetPageIfEmpty(): void
    {
        $currentPage = $this->getPage();

        if ($currentPage > 1 && ! $this->getUsersQuery()->forPage($currentPage, 50)->exists()) {
            $this->previousPage();
        }
    }

    protected function getUsersQuery()
    {
        $yearLevelOrder = DB::connection()->getDriverName() === 'sqlite'
            ? "CASE WHEN trim(year_level) <> '' AND trim(year_level) NOT GLOB '*[^0-9]*' THEN CAST(trim(year_level) AS INTEGER) ELSE 999 END ASC"
            : "CASE WHEN year_level REGEXP '^[0-9]+$' THEN CAST(year_level AS UNSIGNED) ELSE 999 END ASC";

        return User::with(['role', 'organization', 'program.college', 'officerRecord.position', 'signatoryAssignments.role'])
            ->when($this->showRemoved, fn ($q) => $q->onlyTrashed())
            ->when($this->search, function ($query) {
                $query->where(function ($q) {
                    $q->where('first_name', 'like', '%' . $this->search . '%')
                    ->orWhere('middle_name', 'like', '%' . $this->search . '%')
                    ->orWhere('last_name', 'like', '%' . $this->search . '%')
                    ->orWhere('email', 'like', '%' . $this->search . '%')
                    ->orWhere('student_number', 'like', '%' . $this->search . '%')
                    ->orWhere('college', 'like', '%' . $this->search . '%')
                    ->orWhere('year_level', 'like', '%' . $this->search . '%')
                    ->orWhere('academic_status', 'like', '%' . $this->search . '%')
                    ->orWhere('account_status', 'like', '%' . $this->search . '%')
                    ->orWhereHas('role', function ($q2) {
                        $q2->where('role_name', 'like', '%' . $this->search . '%');
                    })
                    ->orWhereHas('organization', function ($q3) {
                        $q3->where('name', 'like', '%' . $this->search . '%');
                    })
                    ->orWhereHas('program', function ($q4) {
                        $q4->where('name', 'like', '%' . $this->search . '%');
                    });
                });
            })
            ->when($this->roleFilter, function ($query) {
                $query->where('role_id', $this->roleFilter);
            })
            ->when($this->statusFilter !== '', function ($query) {
                $status = $this->statusFilter == '1' ? 'active' : 'inactive';
                $query->where('account_status', $status);
            })
            ->when($this->yearFilter !== '', function ($query) {
                $query->where('year_level', $this->yearFilter);
            })
            ->orderByRaw($yearLevelOrder)
            ->orderBy('last_name')
            ->orderBy('first_name');
    }

    public function render()
    {
        $users = $this->getUsersQuery()->paginate(50);

        $roles = Role::orderBy('role_name')->get();

        $selectedUser = $this->showModal && $this->selectedUserId
            ? User::withTrashed()
                ->with(['role', 'organization', 'program.college', 'officerRecord.position', 'signatoryAssignments.role'])
                ->find($this->selectedUserId)
            : null;

        return view('livewire.admin.manage-users', [
            'users' => $users,
            'roles' => $roles,
            'selectedUser' => $selectedUser,
        ])->layout('layouts.app', ['title' => 'Users & Accounts']);
    }
}
