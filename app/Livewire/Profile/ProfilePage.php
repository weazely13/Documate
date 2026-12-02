<?php

namespace App\Livewire\Profile;

use App\Models\Organization;
use App\Models\Program;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Livewire\Component;
use Livewire\WithFileUploads;
use App\Models\College;
use App\Services\EmailConfirmation;
use App\Services\Workflow\SignatureStore;

class ProfilePage extends Component
{
    use WithFileUploads;

    // Mode
    public bool $editing = false;

    // Identity (never editable by the user)
    public string $student_number = '';

    // Personal Information
    public string $honorific = '';
    public string $post_nominals = '';
    public string $first_name = '';
    public string $middle_name = '';
    public string $last_name = '';
    public string $suffix = '';
    public string $sex = '';
    public string $date_of_birth = '';
    public string $contact_number = '';

    // Academic Profile
    public string $college = '';
    public ?int $college_id = null;
    public ?int $program_id = null;
    public ?int $organization_id = null;
    public string $year_level = '';
    public string $section = '';
    public string $academic_status = '';

    // Account Details
    public string $email = '';
    public string $account_status = '';
    public string $role_name = '';
    public ?string $profile_picture = null;

    // Whether this user currently holds an officer post (locks organization)
    public bool $isOfficerLocked = false;

    // Photo upload (temporary Livewire file)
    public $photo = null;

    // Inline password change
    public bool $showPasswordForm = false;
    public string $current_password = '';
    public string $new_password = '';
    public string $new_password_confirmation = '';

    // Select options
    public array $sexOptions = ['Male', 'Female'];

    public array $yearLevelOptions = [
        '1' => '1st Year',
        '2' => '2nd Year',
        '3' => '3rd Year',
        '4' => '4th Year',
        '5' => '5th Year',
    ];
    public string $address = '';

    public array $academicStatusOptions = [
        'Regular', 'Irregular', 'Transferee', 'Returning Student', 'On Leave', 'Graduated',
    ];

    protected array $messages = [
        'email.regex' => 'Only Gmail, Yahoo, or Outlook emails are allowed.',
        'contact_number.regex' => 'Enter a valid PH number (09XXXXXXXXX or +639XXXXXXXXX).',
        'photo.image' => 'The profile photo must be an image.',
        'photo.max' => 'The profile photo may not be larger than 2MB.',
        'new_password.confirmed' => 'The new password confirmation does not match.',
    ];

   public string $signatureData = '';
    public string $signature_password = '';

    /** Email me each time my signature is placed on a document. */
    public bool $signature_email_alerts = true;

    public function mount(): void
    {
        $this->fillFromUser(Auth::user()->loadMissing('role', 'organization', 'program', 'officerRecord'));
        $this->signature_email_alerts = (bool) (Auth::user()->signature_email_alerts ?? true);
        $this->emailCodeSent = ! Auth::user()->hasVerifiedEmail() && app(EmailConfirmation::class)->hasPendingCode(Auth::user());
    }

    /** The 6-digit code typed back to confirm the email address. */
    public string $email_code = '';

    public bool $emailCodeSent = false;

    public function sendEmailCode(EmailConfirmation $confirmation): void
    {
        $this->resetErrorBag('email_code');
        $user = Auth::user();

        if ($message = $confirmation->send($user)) {
            $this->addError('email_code', $message);

            return;
        }

        $this->emailCodeSent = true;
        $this->email_code = '';
        session()->flash('profile_saved', 'We sent a 6-digit code to ' . $user->email . '.');
    }

    public function confirmEmailCode(EmailConfirmation $confirmation): void
    {
        $this->validate(['email_code' => ['required', 'digits:6']], [
            'email_code.required' => 'Enter the 6-digit code from the email.',
            'email_code.digits' => 'The code is 6 digits.',
        ]);

        if ($message = $confirmation->confirm(Auth::user(), $this->email_code)) {
            $this->addError('email_code', $message);

            return;
        }

        $this->reset('email_code', 'emailCodeSent');
        Auth::setUser(Auth::user()->fresh(['role', 'organization', 'program', 'officerRecord']));
        session()->flash('profile_saved', 'Your email address is confirmed.');
    }

    /** Saved as soon as the switch is flipped. */
    public function updatedSignatureEmailAlerts($value): void
    {
        if ($value && ! Auth::user()->hasVerifiedEmail()) {
            $this->signature_email_alerts = (bool) Auth::user()->signature_email_alerts;
            $this->addError('signature_email_alerts', 'Confirm your email address first, so the alerts reach you.');

            return;
        }

        Auth::user()->forceFill(['signature_email_alerts' => (bool) $value])->save();
        session()->flash('profile_saved', $value
            ? 'You will get an email each time you sign a document.'
            : 'Signing confirmation emails are off.');
    }

    /** Signers (role holders, signatory and admin accounts) see the signing-email setting. */
    public function getGivesSignaturesProperty(): bool
    {
        $user = Auth::user();

        return $this->isStaffAccount || $user->isSignatory() || $user->isSignatoryAccount();
    }

    public function saveSignature(SignatureStore $store): void
    {

        $this->validate([
            'signatureData' => ['required', 'string', 'max:400000'],
            'signature_password' => ['required', 'current_password'],
        ], [
            'signatureData.required' => 'Please draw your signature in the box.',
        ], ['signature_password' => 'password']);

        try {
            $store->storeFromDataUrl(Auth::user(), $this->signatureData);
        } catch (\InvalidArgumentException $e) {
            $this->addError('signatureData', $e->getMessage());

            return;
        }

        $this->reset('signatureData', 'signature_password');
        $this->dispatch('signature-saved');
        session()->flash('profile_saved', 'Signature saved.');
    }

    /** A new photo is saved as soon as it is picked; no need to press Save. */
    public function updatedPhoto(): void
    {
        $this->validateOnly('photo', ['photo' => ['nullable', 'image', 'max:2048']]);
        if (! $this->photo) {
            return;
        }

        /** @var User $user */
        $user = Auth::user();
        if ($user->profile_picture) {
            Storage::disk('public')->delete($user->profile_picture);
        }
        $user->forceFill(['profile_picture' => $this->photo->store('profile-photos', 'public')])->save();

        $this->profile_picture = $user->profile_picture;
        $this->reset('photo');
        session()->flash('profile_saved', 'Photo updated.');
    }

    public function removePhoto(): void
    {
        /** @var User $user */
        $user = Auth::user();
        if ($user->profile_picture) {
            Storage::disk('public')->delete($user->profile_picture);
            $user->forceFill(['profile_picture' => null])->save();
        }

        $this->profile_picture = null;
        $this->reset('photo');
        session()->flash('profile_saved', 'Photo removed.');
    }

    /** Throw away unsaved changes. */
    public function discard(): void
    {
        $this->fillFromUser(Auth::user()->fresh(['role', 'organization', 'program', 'officerRecord']));
        $this->resetErrorBag();
    }

    public function toggleEdit(): void
    {
        if ($this->editing) {
            $this->fillFromUser(Auth::user()->fresh(['role', 'organization', 'program', 'officerRecord']));
            $this->reset('photo');
            $this->resetErrorBag();
        }

        $this->editing = ! $this->editing;
    }

    public function save(): void
    {
        /** @var User $user */
        $user = Auth::user();

        $isSignatory = strtolower($this->role_name) === 'signatory';
        $optional = $isSignatory ? 'nullable' : 'required';

        $emailRules = ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)];
        if (! $isSignatory) {
            // Students/admins: personal providers only. Signatories use their official email.
            $emailRules[] = 'regex:/^[a-zA-Z0-9._%+-]+@(gmail|yahoo|outlook)\.com$/';
        }

        $rules = [
            'first_name' => ['required', 'string', 'max:255'],
            'middle_name' => ['nullable', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'suffix' => ['nullable', 'string', 'max:50'],
            'sex' => [$optional, Rule::in($this->sexOptions)],
            'date_of_birth' => [$optional, 'date', 'before_or_equal:today'],
            'email' => $emailRules,
            'contact_number' => [$optional, 'regex:/^(09|\+639)\d{9}$/'],
            'address' => ['nullable', 'string', 'max:250'],
        ];

        // Staff sign documents: their honorific and post-nominals are printed with the signature.
        if ($this->isStaffAccount) {
            $rules['honorific'] = \App\Support\Honorifics::rules();
            $rules['post_nominals'] = array_replace(\App\Support\Honorifics::rules(), [2 => 'max:60']);
        }

        // Academic fields only exist for students/officers.
        if (! $this->isStaffAccount) {
            $rules['college_id'] = ['required', 'exists:colleges,id'];
            $rules['program_id'] = ['required', Rule::exists('programs', 'id')
                ->where('college_id', $this->college_id)->where('is_active', true)];
            $rules['organization_id'] = ['nullable', 'exists:organizations,id', function ($attribute, $value, $fail) {
                if ($value && ! Organization::active()->forProgram($this->program_id)->whereKey($value)->exists()) {
                    $fail('That organization is not available for your program.');
                }
            }];
            $rules['year_level'] = ['required', Rule::in(array_keys($this->yearLevelOptions))];
            $rules['section'] = ['nullable', 'string', 'max:50'];
            $rules['academic_status'] = ['required', Rule::in($this->academicStatusOptions)];
        }

        $validated = $this->validate($rules);
        $validated['email'] = strtolower($validated['email']);

        // Livewire gives '' for blank inputs; a date column must get NULL, not ''.
        foreach (['sex', 'date_of_birth', 'contact_number', 'address', 'honorific', 'post_nominals'] as $key) {
            if (array_key_exists($key, $validated) && $validated[$key] === '') {
                $validated[$key] = null;
            }
        }

        if (! $this->isStaffAccount) {
            // users.college stores the NAME, so keep it in sync with the selected college
            $validated['college'] = College::find($this->college_id)?->name;
            unset($validated['college_id']);

            // Officers can't change college, program, or organization
            if ($this->isOfficerLocked) {
                $validated['college'] = $user->college;
                $validated['program_id'] = $user->program_id;
                $validated['organization_id'] = $user->organization_id;
            }
        }

        $emailChanged = strtolower((string) $user->email) !== $validated['email'];

        $user->fill($validated);
        $user->save();

        // A new address has not been shown to exist yet: it must be confirmed again.
        if ($emailChanged) {
            app(EmailConfirmation::class)->reset($user);
            $this->reset('email_code', 'emailCodeSent');
        }

        $freshUser = $user->fresh(['role', 'organization', 'program', 'officerRecord']);
        Auth::setUser($freshUser);
        $this->fillFromUser($freshUser);
        $this->reset('photo');
        $this->editing = false;

        session()->flash('profile_saved', $emailChanged
            ? 'Profile updated. Confirm your new email address under Account.'
            : 'Profile updated successfully.');
    }

    public function togglePasswordForm(): void
    {
        $this->showPasswordForm = ! $this->showPasswordForm;
        $this->reset('current_password', 'new_password', 'new_password_confirmation');
        $this->resetErrorBag(['current_password', 'new_password', 'new_password_confirmation']);
    }
    public function updatePassword(): void
    {
        $validated = $this->validate([
            'current_password' => ['required', 'string', 'current_password'],
            'new_password' => ['required', 'string', Password::defaults(), 'confirmed'],
        ]);

        Auth::user()->update([
            'password' => Hash::make($validated['new_password']),
        ]);

        $this->reset('current_password', 'new_password', 'new_password_confirmation');
        $this->showPasswordForm = false;

        session()->flash('password_saved', 'Password updated successfully.');
    }

    public function getIsAdminProperty(): bool
    {
        return strtolower($this->role_name) === 'admin';
    }
    public function getIsStaffAccountProperty(): bool
    {
        return $this->isAdmin || strtolower($this->role_name) === 'signatory';
    }

    public function getFullNameProperty(): string
    {
        $parts = [
            $this->first_name,
            $this->middle_name,
            $this->last_name,
        ];

        $fullName = trim(preg_replace('/\s+/', ' ', implode(' ', array_filter($parts))));

        return trim($fullName . ($this->suffix ? ' ' . $this->suffix : '')) ?: 'DocuMate User';
    }

    public function getInitialsProperty(): string
    {
        $first = strtoupper(substr(trim($this->first_name), 0, 1));
        $last = strtoupper(substr(trim($this->last_name), 0, 1));

        return trim($first . $last) ?: 'DM';
    }

    public function getAcademicLineProperty(): string
    {
        if ($this->isAdmin) {
            return 'System Administrator';
        }

        $programName = optional(Program::find($this->program_id))->name;
        $program = trim((string) preg_replace('/^Bachelor of (Science|Arts) in /i', 'B$1 ', (string) $programName));
        $program = str_replace(['BScience ', 'BArts '], ['BS ', 'BA '], $program);

        $yearLabel = $this->yearLevelOptions[$this->year_level] ?? ($this->year_level ? $this->year_level . ' Year' : null);

        return collect([$program ?: $this->role_name, $yearLabel, $this->section])
            ->filter()
            ->implode(' • ');
    }

    /** @return array{percent: int, missing: array<int, string>} */
    public function getCompletenessProperty(): array
    {
        $fields = [
            'Photo' => $this->profile_picture,
            'Sex' => $this->sex,
            'Date of birth' => $this->date_of_birth,
            'Mobile number' => $this->contact_number,
            'Address' => $this->address,
        ];
        if (! $this->isStaffAccount) {
            $fields += [
                'Program' => $this->program_id,
                'Year level' => $this->year_level,
                'Section' => $this->section,
                'Academic status' => $this->academic_status,
            ];
        }
        $fields['E-signature'] = Auth::user()->signature_path;

        $missing = array_keys(array_filter($fields, fn ($v) => blank($v)));

        return [
            'percent' => (int) round(100 * (count($fields) - count($missing)) / count($fields)),
            'missing' => $missing,
        ];
    }

    public function getPhotoUrlProperty(): ?string
    {
        return $this->profile_picture ? Storage::url($this->profile_picture) : null;
    }

    public function getStatusLabelProperty(): string
    {
        return match ($this->account_status) {
            'pending_verification' => 'Pending Verification',
            'active' => 'Active',
            'inactive' => 'Inactive',
            'suspended' => 'Suspended',
            default => ucfirst(str_replace('_', ' ', $this->account_status)),
        };
    }

    public function getStatusBadgeClassProperty(): string
    {
        return match ($this->account_status) {
            'active' => 'bg-emerald-400/20 text-emerald-50 ring-1 ring-inset ring-emerald-300/40',
            'pending_verification' => 'bg-amber-400/20 text-amber-50 ring-1 ring-inset ring-amber-300/40',
            'inactive' => 'bg-gray-400/20 text-gray-50 ring-1 ring-inset ring-gray-300/40',
            'suspended' => 'bg-red-400/20 text-red-50 ring-1 ring-inset ring-red-300/40',
            default => 'bg-white/15 text-white ring-1 ring-inset ring-white/20',
        };
    }

    public function getCollegeOptionsProperty()
    {
        return College::orderBy('code')->get();
    }

    public function getProgramOptionsProperty()
    {
        if (! $this->college_id) return collect();
        return Program::active()->where('college_id', $this->college_id)->orderBy('name')->get();
    }

   public function getOrganizationOptionsProperty()
    {
        if (! $this->program_id) return collect();
        return Organization::active()->forProgram($this->program_id)->orderBy('name')->get();
    }

    public function updatedCollegeId($value)
    {
        $this->college = $value ? (string) College::find($value)?->name : '';
        $this->program_id = null;
        $this->organization_id = null;
    }

    public function updatedProgramId()
    {
        $this->organization_id = null;
    }

    public function getSelectedProgramNameProperty(): ?string
    {
        return $this->program_id ? optional(Program::find($this->program_id))->name : null;
    }

    public function getSelectedOrganizationNameProperty(): ?string
    {
        return $this->organization_id ? optional(Organization::find($this->organization_id))->name : null;
    }

    protected function fillFromUser(User $user): void
    {
        $this->student_number = (string) ($user->student_number ?? '');
        $this->honorific = (string) ($user->honorific ?? '');
        $this->post_nominals = (string) ($user->post_nominals ?? '');
        $this->first_name = (string) ($user->first_name ?? '');
        $this->middle_name = (string) ($user->middle_name ?? '');
        $this->last_name = (string) ($user->last_name ?? '');
        $this->suffix = (string) ($user->suffix ?? '');
        $this->sex = (string) ($user->sex ?? '');
        $this->date_of_birth = $user->date_of_birth ? (string) $user->date_of_birth : '';
        $this->contact_number = (string) ($user->contact_number ?? '');
        $this->address = (string) ($user->address ?? '');
        $this->college = (string) ($user->college ?? '');
        $this->college_id = $user->program?->college_id
            ?? College::where('name', $this->college)->value('id');
        $this->program_id = $user->program_id;
        $this->organization_id = $user->organization_id;
        $this->year_level = (string) ($user->year_level ?? '');
        $this->section = (string) ($user->section ?? '');
        $this->academic_status = (string) ($user->academic_status ?? '');
        $this->email = (string) ($user->email ?? '');
        $this->account_status = (string) ($user->account_status ?? '');
        $this->role_name = (string) ($user->role->role_name ?? 'User');
        $this->profile_picture = $user->profile_picture;
        $this->isOfficerLocked = method_exists($user, 'isOfficer') ? $user->isOfficer() : false;
    }
    public function updatedEmail(): void
    {
        $this->resetErrorBag('email');
        $email = strtolower(trim($this->email));

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $taken = User::withTrashed()
            ->where('id', '<>', Auth::id())
            ->whereRaw('LOWER(email) = ?', [$email])
            ->exists();

        if ($taken) {
            $this->addError('email', 'That email is already used by another account.');
        }
    }

    public function render()
    {
        return view('livewire.profile.profile-page')
            ->layout('layouts.app', ['title' => 'Profile']);
    }
}