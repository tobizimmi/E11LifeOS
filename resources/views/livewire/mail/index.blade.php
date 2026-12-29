<?php

use App\Livewire\Concerns\AddsUploads;
use App\Livewire\Concerns\InteractsWithHousehold;
use App\Livewire\Concerns\PicksMails;
use App\Livewire\Concerns\SortsMail;
use App\Livewire\Concerns\WaitsForAnswers;
use App\Models\Attachment;
use App\Models\Item;
use App\Models\MailAccount;
use App\Models\MailDraft;
use App\Models\MailMessage;
use App\Models\PaperlessInstance;
use App\Models\ShoppingList;
use App\Support\Mail\Mailbox;
use App\Support\Mail\MailDates;
use App\Support\Mail\MailHtml;
use App\Support\Mail\MailSender;
use App\Support\Mail\MailSwipeActions;
use App\Support\Mail\MailSync;
use App\Support\Mail\MailThreads;
use App\Support\Mail\MailTidy;
use App\Support\Mail\MimeMessage;
use App\Support\Paperless\PaperlessUploader;
use App\Support\QuickCapture;
use App\Support\Security\VirusScanner;
use App\Support\ShoppingLists;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

new #[Layout('layouts.app')] class extends Component
{
    use InteractsWithHousehold, PicksMails, SortsMail, WaitsForAnswers, AddsUploads;

    /** Attachment types that can be archived to Paperless (documents and photos). */
    public const PAPERLESS_TYPES = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'image/heic'];

    /** Server folder the trash action moves a mail into (the archive folder depends on the server). */
    public const TRASH_FOLDER = 'Trash';

    /** Mails per page in the list. */
    private const PAGE = 100;

    /** The chosen account; null shows the shared inbox of all accounts. */
    public ?int $selectedAccountId = null;

    public int $shown = self::PAGE;

    public ?int $openId = null;

    public string $folder = 'INBOX';

    public bool $showHtml = true;

    public bool $loadImages = false;

    public string $search = '';

    public string $flash = '';

    /**
     * After turning a mail into a task/note/inbox entry, offer to open it or stay in the mail.
     *
     * @var array{message: string, label: string, url: string}|null
     */
    public ?array $created = null;

    // ── Create-from-mail chooser (text / attachments / link) ─────────
    /** The mail currently being turned into a task/note/inbox entry, or null when closed. */
    public ?int $creatingFromId = null;

    public string $createTarget = 'task';

    public bool $createWithText = true;

    public bool $createWithAttachments = false;

    public bool $createWithLink = true;

    // ── Account form ─────────────────────────────────────────────────
    public bool $showAccountForm = false;

    public ?int $editingAccountId = null;

    public string $aLabel = '';

    public string $aColor = MailAccount::COLORS[0];

    public string $aProvider = MailAccount::PROVIDER_GENERIC;

    public string $aImapHost = '';

    public int $aImapPort = 993;

    public string $aImapEncryption = 'ssl';

    public string $aSmtpHost = '';

    public ?int $aSmtpPort = 465;

    public string $aSmtpEncryption = 'ssl';

    public bool $aValidateCert = true;

    public bool $aNotify = true;

    public string $aUsername = '';

    public string $aPassword = '';

    public string $aSignature = '';

    public string $testMessage = '';

    public ?bool $testOk = null;

    // ── Compose / reply ──────────────────────────────────────────────
    public bool $showCompose = false;

    /** The account the mail is sent from. */
    public ?int $composeAccountId = null;

    public string $composeTo = '';

    public string $composeCc = '';

    public string $composeBcc = '';

    public string $composeSubject = '';

    public string $composeBody = '';

    /** @var array<int, \Livewire\Features\SupportFileUploads\TemporaryUploadedFile> newly picked attachments for the mail being composed */
    public array $composeAttachments = [];

    /** The draft being edited, so sending can remove it afterwards. */
    public ?int $composeDraftId = null;

    /** The message being replied to/forwarded, for In-Reply-To/References headers. */
    public ?int $composeReplyToId = null;

    /**
     * Opening the module with ?ref=<message-id> jumps straight to that mail. The lookup is by the
     * RFC Message-ID, which survives a folder move, so a link from a task/note still works after the
     * mail was archived (the sync re-creates the row in its new folder with the same message_id).
     */
    public function mount(): void
    {
        $ref = trim((string) request()->query('ref', ''));

        if ($ref !== '') {
            $this->openByRef($ref);
        }

        $this->showWaits = request()->boolean('waits');

        if (request()->boolean('walk')) {
            $this->startWalking();
        } elseif (is_numeric($follow = request()->query('follow'))) {
            $this->followUp((int) $follow);
        }

        if (is_string($tab = request()->query('tidy'))) {
            $this->openSorting($tab);
        }
    }

    private function openByRef(string $messageId): void
    {
        $householdId = $this->householdId ?? $this->currentUser()->currentHousehold()?->id;

        if ($householdId === null) {
            return;
        }

        $message = MailMessage::query()
            ->forUser($this->currentUser(), (int) $householdId)
            ->where('message_id', $messageId)
            ->orderByDesc('date')
            ->first();

        if ($message) {
            $this->selectedAccountId = $message->mail_account_id;
            $this->folder = $message->folder;
            $this->openId = $message->id;
            $this->group = $message->mark->value ?? $message->category->value ?? 'personal';
            $message->woken_at && $message->forceFill(['woken_at' => null])->save();
        }
    }

    /**
     * @return Collection<int, MailAccount>
     */
    #[Computed]
    public function accounts(): Collection
    {
        return MailAccount::query()->forUser($this->currentUser(), (int) $this->householdId)->orderBy('label')->get();
    }

    /**
     * The chosen account. With a single account there is nothing to choose.
     */
    #[Computed]
    public function selectedAccount(): ?MailAccount
    {
        return $this->accounts->firstWhere('id', $this->selectedAccountId) ?? ($this->accounts->count() === 1 ? $this->accounts->first() : null);
    }

    /**
     * Whether the inboxes of all accounts are shown in one list.
     */
    #[Computed]
    public function isUnified(): bool
    {
        return $this->selectedAccount === null && $this->accounts->count() > 1;
    }

    /**
     * The accounts whose mail is on screen.
     *
     * @return list<int>
     */
    private function shownAccountIds(): array
    {
        return $this->selectedAccount ? [$this->selectedAccount->id] : array_values($this->accounts->modelKeys());
    }

    /**
     * The folders of every account with their unread mails.
     *
     * @return array<int, list<array{name: string, unread: int}>>
     */
    #[Computed]
    public function folderTree(): array
    {
        return MailThreads::folders(array_values($this->accounts->modelKeys()));
    }

    /**
     * The mail list, grouped into conversations (one row per thread, newest first).
     *
     * @return array{rows: Collection<int, array{message: MailMessage, count: int, unread: int}>, more: bool, previews: array<int, string>}
     */
    #[Computed]
    public function messages(): array
    {
        $list = MailThreads::list($this->shownAccountIds(), $this->isUnified && $this->folder !== MailThreads::SNOOZED ? 'INBOX' : $this->folder, $this->search, $this->shown, $this->shownCategory(), $this->shownMark());

        return $list + ['previews' => MailThreads::previews(array_values($list['rows']->map(fn (array $row): int => $row['message']->id)->all()))];
    }

    public function showMore(): void
    {
        $this->shown = min(500, $this->shown + self::PAGE);
    }

    /**
     * The other mails in the open mail's conversation (across folders, oldest first).
     *
     * @return Collection<int, MailMessage>
     */
    #[Computed]
    public function threadSiblings(): Collection
    {
        $message = $this->openMessage;

        if (! $message || ! $message->thread_key) {
            return collect();
        }

        return MailMessage::query()
            ->where('mail_account_id', $message->mail_account_id)
            ->where('thread_key', $message->thread_key)
            ->where('id', '!=', $message->id)
            ->orderBy('date')->get();
    }

    #[Computed]
    public function openMessage(): ?MailMessage
    {
        return $this->openId ? $this->ownedMessage($this->openId) : null;
    }

    /**
     * The open mail's HTML body prepared for the sandboxed iframe, or null when it has no HTML part
     * or the member switched to the plain-text view.
     *
     * @return array{html: string, blocked: bool}|null
     */
    #[Computed]
    public function renderedHtml(): ?array
    {
        $message = $this->openMessage;

        if (! $this->showHtml || ! $message || ! $message->body_html) {
            return null;
        }

        return MailHtml::render((string) $message->body_html, $this->loadImages);
    }

    /**
     * The account a mail belongs to (in the shared inbox each mail may have another one).
     */
    private function accountOf(MailMessage $message): ?MailAccount
    {
        return $this->accounts->firstWhere('id', $message->mail_account_id);
    }

    /**
     * Whether a Paperless archive is connected for the member, so attachments can be archived.
     */
    #[Computed]
    public function paperlessConnected(): bool
    {
        return PaperlessInstance::defaultFor($this->currentUser()) !== null;
    }

    public function selectAll(): void
    {
        $this->showBox(null, 'INBOX');
    }

    public function selectAccount(int $id): void
    {
        $this->showBox($this->accounts->firstWhere('id', $id)?->id, 'INBOX');
    }

    public function openFolder(string $folder, ?int $accountId = null): void
    {
        $account = $accountId ? $this->accounts->firstWhere('id', $accountId) : $this->selectedAccount;

        if ($account && in_array($folder, array_column($this->folderTree[$account->id] ?? [], 'name'), true)) {
            $this->showBox($account->id, $folder);
        }
    }

    private function showBox(?int $accountId, string $folder): void
    {
        $this->selectedAccountId = $accountId;
        $this->folder = $folder;
        $this->group = 'personal';
        $this->askAlways = null;
        $this->markUndo = null;
        $this->walking = false;
        $this->openId = null;
        $this->search = '';
        $this->shown = self::PAGE;
        unset($this->selectedAccount, $this->isUnified);
        $this->forgetLists();
    }

    public function open(int $id): void
    {
        $message = $this->ownedMessage($id);

        if (! $message) {
            return;
        }

        $this->openId = $message->id;
        $this->showHtml = true;
        $this->loadImages = false;
        $this->created = null;
        $this->askAlways = null;

        if (! $message->is_read || $message->woken_at) {
            $message->forceFill(['is_read' => true, 'woken_at' => null])->save();
            $this->forgetLists();
        }
    }

    public function loadRemoteImages(): void
    {
        $this->loadImages = true;
    }

    public function close(): void
    {
        $this->openId = null;
        $this->created = null;
    }

    // ── Compose / reply / forward (SMTP) ─────────────────────────────
    public function compose(): void
    {
        $this->resetCompose();
        $this->composeAccountId = $this->composeAccount()?->id;
        $this->composeBody = $this->signatureBlock();
        $this->showCompose = true;
    }

    public function reply(int $id): void
    {
        $message = $this->ownedMessage($id);

        if (! $message) {
            return;
        }

        $this->resetCompose();
        $this->composeAccountId = $message->mail_account_id;
        $this->composeTo = (string) $message->from_address;
        $this->composeSubject = $this->prefixedSubject('Re', (string) $message->subject);
        $this->composeBody = $this->signatureBlock()."\n\n".$this->quote($message);
        $this->composeReplyToId = $message->id;
        $this->showCompose = true;
    }

    public function forward(int $id): void
    {
        $message = $this->ownedMessage($id);

        if (! $message) {
            return;
        }

        $this->resetCompose();
        $this->composeAccountId = $message->mail_account_id;
        $this->composeSubject = $this->prefixedSubject('Fwd', (string) $message->subject);
        $this->composeBody = $this->signatureBlock()."\n\n".$this->quote($message);
        $this->showCompose = true;
    }

    private function resetCompose(): void
    {
        $this->reset(['composeAccountId', 'composeTo', 'composeCc', 'composeBcc', 'composeSubject', 'composeBody', 'composeReplyToId', 'composeDraftId', 'composeAttachments', 'composeWait', 'composeWaitId']);
    }

    /**
     * The accounts that can send (an outgoing server is set).
     *
     * @return Collection<int, MailAccount>
     */
    #[Computed]
    public function senders(): Collection
    {
        return $this->accounts->filter(fn (MailAccount $account): bool => (string) $account->smtp_host !== '')->values();
    }

    /**
     * The account the mail is written with: the chosen one, else the one on screen, else the first that can send.
     */
    private function composeAccount(): ?MailAccount
    {
        if ($this->composeAccountId) {
            return $this->accounts->firstWhere('id', $this->composeAccountId);
        }

        return $this->selectedAccount ?? $this->senders->first();
    }

    /**
     * The sender's signature as a sign-off block ("-- \n…"), or an empty string.
     */
    private function signatureBlock(): string
    {
        $signature = trim((string) $this->composeAccount()?->signature);

        return $signature !== '' ? "\n\n-- \n".$signature : '';
    }

    /**
     * Another sender: its signature takes the place of the previous one.
     */
    public function sendFrom(int $accountId): void
    {
        if (! $this->senders->contains('id', $accountId)) {
            return;
        }

        $old = $this->signatureBlock();
        $this->composeAccountId = $accountId;
        $new = $this->signatureBlock();
        $position = $old !== '' ? mb_strpos($this->composeBody, $old) : false;

        if ($position !== false) {
            $this->composeBody = mb_substr($this->composeBody, 0, $position).$new.mb_substr($this->composeBody, $position + mb_strlen($old));
        } elseif ($old === '' && $new !== '' && trim($this->composeBody) === '') {
            $this->composeBody = $new;
        }
    }

    public function removeAttachment(int $index): void
    {
        unset($this->composeAttachments[$index]);
        $this->composeAttachments = array_values($this->composeAttachments);
    }

    public function sendMail(MailSender $sender): void
    {
        $account = $this->composeAccount();

        if (! $account) {
            return;
        }

        Validator::make([
            'composeTo' => $this->composeTo,
            'composeBody' => $this->composeBody,
        ], [
            'composeTo' => ['required', 'string', 'max:2000'],
            'composeBody' => ['nullable', 'string', 'max:100000'],
        ])->validate();

        $options = [
            'cc' => $this->composeCc,
            'bcc' => $this->composeBcc,
            'attachments' => $this->collectedAttachments(),
        ];

        if ($this->composeReplyToId) {
            $original = $this->ownedMessage($this->composeReplyToId);

            if ($original?->message_id) {
                $options['in_reply_to'] = '<'.trim($original->message_id, '<>').'>';
                $options['references'] = $options['in_reply_to'];
            }
        }

        try {
            $messageId = $sender->send($account, $this->composeTo, $this->composeSubject, $this->composeBody, $options);
        } catch (\Throwable $exception) {
            $this->flash = __('Sending failed: :error', ['error' => $exception->getMessage()]);

            return;
        }

        if ($this->composeDraftId) {
            MailDraft::query()->forUser($this->currentUser(), (int) $this->householdId)->whereKey($this->composeDraftId)->delete();
            unset($this->drafts);
        }

        $waiting = $this->waitForSent($messageId);
        $this->showCompose = false;
        $this->resetCompose();
        $this->flash = $waiting ? __('Mail sent. You will be reminded if nobody answers.') : __('Mail sent.');
    }

    /**
     * Reads the picked uploads into the shape {@see MailSender} attaches.
     *
     * @return list<array{name: string, mime: string, content: string}>
     */
    private function collectedAttachments(): array
    {
        $attachments = [];

        foreach ($this->composeAttachments as $file) {
            $path = $file->getRealPath();

            if ($path === false) {
                continue;
            }

            $attachments[] = [
                'name' => mb_substr($file->getClientOriginalName(), 0, 255),
                'mime' => $file->getMimeType() ?: 'application/octet-stream',
                'content' => (string) file_get_contents($path),
            ];
        }

        return $attachments;
    }

    public function updatedComposeAttachments(): void
    {
        $max = 10 * 1024 * 1024;
        $kept = [];

        foreach ($this->composeAttachments as $file) {
            if (count($kept) >= 5) {
                break;
            }

            if ($file->getSize() !== false && $file->getSize() <= $max) {
                $kept[] = $file;
            } else {
                $this->flash = __(':file is too large (max. 10 MB).', ['file' => $file->getClientOriginalName()]);
            }
        }

        $this->composeAttachments = $kept;
    }

    // ── Drafts ───────────────────────────────────────────────────────
    /**
     * @return Collection<int, MailDraft>
     */
    #[Computed]
    public function drafts(): Collection
    {
        return MailDraft::query()->whereIn('mail_account_id', $this->shownAccountIds())->latest('updated_at')->limit(50)->get();
    }

    public function saveDraft(): void
    {
        $account = $this->composeAccount();

        if (! $account) {
            return;
        }

        $data = [
            'to_addresses' => mb_substr($this->composeTo, 0, 2000) ?: null,
            'cc' => mb_substr($this->composeCc, 0, 2000) ?: null,
            'bcc' => mb_substr($this->composeBcc, 0, 2000) ?: null,
            'subject' => mb_substr($this->composeSubject, 0, 998) ?: null,
            'body' => mb_substr($this->composeBody, 0, 100000) ?: null,
            'reply_to_id' => $this->composeReplyToId,
        ];

        $draft = $this->composeDraftId
            ? MailDraft::query()->forUser($this->currentUser(), (int) $this->householdId)->find($this->composeDraftId)
            : null;

        if ($draft) {
            $draft->update($data + ['mail_account_id' => $account->id]);
        } else {
            $draft = MailDraft::create(array_merge($data, ['mail_account_id' => $account->id, 'user_id' => $this->currentUser()->id]));
        }

        $this->composeDraftId = $draft->id;
        unset($this->drafts);
        $this->flash = __('Draft saved.');
    }

    public function loadDraft(int $id): void
    {
        $draft = MailDraft::query()->forUser($this->currentUser(), (int) $this->householdId)->find($id);

        if (! $draft) {
            return;
        }

        $this->composeAccountId = $draft->mail_account_id;
        $this->composeTo = (string) $draft->to_addresses;
        $this->composeCc = (string) $draft->cc;
        $this->composeBcc = (string) $draft->bcc;
        $this->composeSubject = (string) $draft->subject;
        $this->composeBody = (string) $draft->body;
        $this->composeReplyToId = $draft->reply_to_id;
        $this->composeDraftId = $draft->id;
        $this->composeAttachments = [];
        $this->showCompose = true;
    }

    public function deleteDraft(int $id): void
    {
        MailDraft::query()->forUser($this->currentUser(), (int) $this->householdId)->whereKey($id)->delete();

        if ($this->composeDraftId === $id) {
            $this->composeDraftId = null;
        }

        unset($this->drafts);
    }

    private function ownedMessage(int $id): ?MailMessage
    {
        return MailMessage::query()->whereIn('mail_account_id', $this->accounts->modelKeys())->find($id);
    }

    private function prefixedSubject(string $prefix, string $subject): string
    {
        $subject = trim($subject);

        return str_starts_with(mb_strtolower($subject), mb_strtolower($prefix).':') ? $subject : $prefix.': '.$subject;
    }

    private function quote(MailMessage $message): string
    {
        $header = __('On :date, :sender wrote:', [
            'date' => $message->date?->isoFormat('LLL') ?? '',
            'sender' => $message->fromLabel(),
        ]);
        $quoted = collect(preg_split('/\R/u', (string) $message->body_text) ?: [])
            ->map(fn (string $line) => '> '.$line)->implode("\n");

        return $header."\n".$quoted;
    }

    // ── Account management ───────────────────────────────────────────
    public function newAccount(): void
    {
        $this->reset(['editingAccountId', 'aLabel', 'aImapHost', 'aSmtpHost', 'aUsername', 'aPassword', 'aSignature', 'testMessage', 'testOk']);
        $this->aColor = MailAccount::nextColor($this->currentUser()->id);
        $this->aProvider = MailAccount::PROVIDER_GENERIC;
        $this->aImapPort = 993;
        $this->aImapEncryption = 'ssl';
        $this->aSmtpPort = 465;
        $this->aSmtpEncryption = 'ssl';
        $this->aValidateCert = true;
        $this->aNotify = true;
        $this->showAccountForm = true;
    }

    /**
     * Fills the form with the usual Proton Bridge settings (Bridge runs on a reachable host and
     * exposes IMAP on 1143 / SMTP on 1025 with STARTTLS and a Bridge-generated password).
     */
    public function applyProtonPreset(): void
    {
        $this->aProvider = MailAccount::PROVIDER_PROTON_BRIDGE;
        $this->aImapPort = 1143;
        $this->aImapEncryption = 'tls';
        $this->aSmtpPort = 1025;
        $this->aSmtpEncryption = 'tls';
        $this->aValidateCert = false;

        if ($this->aLabel === '') {
            $this->aLabel = 'Proton';
        }
    }

    public function editAccount(int $id): void
    {
        $account = $this->accounts->firstWhere('id', $id);

        if (! $account) {
            return;
        }

        $this->editingAccountId = $account->id;
        $this->aLabel = $account->label;
        $this->aColor = $account->displayColor();
        $this->aProvider = $account->provider;
        $this->aImapHost = $account->imap_host;
        $this->aImapPort = $account->imap_port;
        $this->aImapEncryption = $account->imap_encryption;
        $this->aSmtpHost = (string) $account->smtp_host;
        $this->aSmtpPort = $account->smtp_port;
        $this->aSmtpEncryption = (string) ($account->smtp_encryption ?: 'ssl');
        $this->aValidateCert = $account->validate_cert;
        $this->aNotify = $account->notify_new_mail;
        $this->aUsername = $account->username;
        $this->aPassword = '';
        $this->aSignature = (string) $account->signature;
        $this->testMessage = '';
        $this->testOk = null;
        $this->showAccountForm = true;
    }

    /**
     * @return array<string, mixed>
     */
    private function accountData(): array
    {
        return [
            'label' => trim($this->aLabel),
            'color' => strtolower($this->aColor),
            'provider' => in_array($this->aProvider, MailAccount::PROVIDERS, true) ? $this->aProvider : MailAccount::PROVIDER_GENERIC,
            'imap_host' => trim($this->aImapHost),
            'imap_port' => $this->aImapPort,
            'imap_encryption' => $this->aImapEncryption,
            'smtp_host' => trim($this->aSmtpHost) ?: null,
            'smtp_port' => $this->aSmtpPort,
            'smtp_encryption' => trim($this->aSmtpHost) !== '' ? $this->aSmtpEncryption : null,
            'validate_cert' => $this->aValidateCert,
            'notify_new_mail' => $this->aNotify,
            'username' => trim($this->aUsername),
            'signature' => trim($this->aSignature) ?: null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function accountRules(): array
    {
        return [
            'aLabel' => ['required', 'string', 'max:80'],
            'aColor' => ['required', 'string', 'regex:'.MailAccount::COLOR_PATTERN],
            'aProvider' => ['required', 'in:'.implode(',', MailAccount::PROVIDERS)],
            'aImapHost' => ['required', 'string', 'max:255'],
            'aImapPort' => ['required', 'integer', 'min:1', 'max:65535'],
            'aImapEncryption' => ['required', 'in:'.implode(',', MailAccount::ENCRYPTIONS)],
            'aSmtpPort' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'aUsername' => ['required', 'string', 'max:255'],
            'aPassword' => [$this->editingAccountId ? 'nullable' : 'required', 'string', 'max:255'],
        ];
    }

    /**
     * Validates the account form. Uses the Validator facade (not $this->validate()) because the
     * latter's error-bag/session handling triggers a 419 on this component under test.
     */
    private function validatedAccount(): void
    {
        Validator::make([
            'aLabel' => $this->aLabel,
            'aColor' => $this->aColor,
            'aProvider' => $this->aProvider,
            'aImapHost' => $this->aImapHost,
            'aImapPort' => $this->aImapPort,
            'aImapEncryption' => $this->aImapEncryption,
            'aSmtpPort' => $this->aSmtpPort,
            'aUsername' => $this->aUsername,
            'aPassword' => $this->aPassword,
        ], $this->accountRules())->validate();
    }

    public function saveAccount(): void
    {
        $this->validatedAccount();

        $data = $this->accountData();

        $account = $this->editingAccountId
            ? ($this->accounts->firstWhere('id', $this->editingAccountId) ?? new MailAccount)
            : new MailAccount(['user_id' => $this->currentUser()->id, 'household_id' => (int) $this->householdId]);

        if (! $this->editingAccountId || $this->aPassword !== '') {
            $data['password'] = $this->aPassword;
        }

        $account->fill($data)->save();
        unset($this->accounts, $this->selectedAccount, $this->isUnified, $this->folderTree, $this->messages);

        // A new account opens; changing one (its colour, say) stays where the member is.
        if (! $this->editingAccountId) {
            $this->showBox($account->id, 'INBOX');
        }

        $this->showAccountForm = false;
        $this->flash = __('Mail account saved.');
    }

    public function deleteAccount(int $id): void
    {
        $account = $this->accounts->firstWhere('id', $id);
        $account?->delete();
        unset($this->accounts, $this->folderTree);
        $this->showAccountForm = false;
        $this->showBox(null, 'INBOX');

        $this->flash = __('Mail account removed.');
    }

    public function testConnection(): void
    {
        $this->validatedAccount();
        $data = $this->accountData();
        $password = $this->aPassword;

        if ($password === '' && $this->editingAccountId) {
            $password = (string) $this->accounts->firstWhere('id', $this->editingAccountId)?->password;
        }

        $mailbox = app(Mailbox::class);

        try {
            $mailbox->open([
                'host' => $data['imap_host'], 'port' => $data['imap_port'], 'encryption' => $data['imap_encryption'],
                'validate_cert' => $data['validate_cert'], 'username' => $data['username'], 'password' => $password,
                'household_id' => (int) $this->householdId,
            ], false);
            $state = $mailbox->selectFolder('INBOX');
            $mailbox->logout();
            $this->testOk = true;
            $this->testMessage = __(':count mails in the inbox.', ['count' => $state['exists']]);
        } catch (\Throwable $exception) {
            $this->testOk = false;
            $this->testMessage = $exception->getMessage();
        }
    }

    /**
     * Fetches new mail of the account on screen, or of all accounts in the shared inbox. An account
     * that cannot be reached does not stop the others.
     */
    public function syncNow(): void
    {
        $new = 0;
        $errors = [];

        foreach ($this->selectedAccount ? [$this->selectedAccount] : $this->accounts->all() as $account) {
            try {
                $new += app(MailSync::class)->syncAccount($account);
            } catch (\Throwable $exception) {
                $account->forceFill(['last_error' => mb_substr($exception->getMessage(), 0, 300)])->save();
                $errors[] = $account->label.' – '.$exception->getMessage();
            }
        }

        $this->forgetLists();
        $this->lastMoveId = null;
        $this->markUndo = null;
        $loaded = trans_choice(':count new mail loaded.|:count new mails loaded.', $new, ['count' => $new]);
        $this->flash = $errors === [] ? $loaded : ($new > 0 ? $loaded.' ' : '').__('Sync failed: :error', ['error' => implode('; ', $errors)]);
    }

    // ── Reuse a mail inside the tool ─────────────────────────────────
    private function markProcessed(MailMessage $message, string $as): void
    {
        $message->forceFill(['processed_as' => $as])->save();
        unset($this->messages);
    }

    /**
     * Opens the "create from this mail" chooser (text / attachments / link) for the given target.
     */
    public function startCreate(int $id, string $target): void
    {
        if (! $this->openMessageOwned($id)) {
            return;
        }

        $this->creatingFromId = $id;
        $this->createTarget = in_array($target, ['task', 'note', 'inbox'], true) ? $target : 'task';
        $this->createWithText = true;
        $this->createWithAttachments = false;
        $this->createWithLink = true;
    }

    /**
     * Puts a date found in the mail into the calendar, visible to the household or to the member only.
     */
    public function takeDate(int $id, string $key, bool $private = false): void
    {
        $message = $this->openMessageOwned($id);
        $row = $message ? collect(MailDates::in($message, (int) $this->householdId))->firstWhere('key', $key) : null;

        if (! $message || ! $row || $row['taken']) {
            return;
        }

        $item = MailDates::take($this->currentUser(), (int) $this->householdId, $message, $row, $private);
        $this->markProcessed($message, 'task');
        $this->dispatch('toast', message: __('In the calendar: :title', ['title' => $row['title']]), action: $item ? ['label' => __('Undo'), 'event' => 'mail-date-undo', 'params' => ['id' => $item->id]] : null);
    }

    #[On('mail-date-undo')]
    public function undoDate(int $id): void
    {
        Item::query()->forHousehold((int) $this->householdId)->ofType(Item::TYPE_TODO)->where('created_by', $this->currentUser()->id)->where('created_at', '>=', now()->subMinutes(10))->find($id)?->delete();
    }

    public function cancelCreate(): void
    {
        $this->creatingFromId = null;
    }

    public function confirmCreate(): void
    {
        $id = $this->creatingFromId;
        $this->creatingFromId = null;

        $message = $id ? $this->openMessageOwned($id) : null;

        if ($message) {
            $this->createFromMail($message, $this->createTarget, $this->createWithText, $this->createWithAttachments, $this->createWithLink);
        }
    }

    public function toTask(int $id): void
    {
        $this->runCreate($id, 'task');
    }

    public function toInbox(int $id): void
    {
        $this->runCreate($id, 'inbox');
    }

    public function toNote(int $id): void
    {
        $this->runCreate($id, 'note');
    }

    private function runCreate(int $id, string $target): void
    {
        $message = $this->openMessageOwned($id);

        if ($message) {
            $this->createFromMail($message, $target, true, false, true);
        }
    }

    /**
     * Turns a mail into a task/note/inbox entry, carrying over the chosen pieces: the body text, the
     * attachments (imported into the household files, reusable everywhere) and/or a stable link back
     * to the mail that still resolves after the mail is archived.
     */
    private function createFromMail(MailMessage $message, string $target, bool $withText, bool $withAttachments, bool $withLink): void
    {
        $user = $this->currentUser();
        $householdId = (int) $this->householdId;
        $subject = (string) ($message->subject ?: __('Mail without subject'));

        $parts = [];

        if ($withText && trim((string) $message->body_text) !== '') {
            $parts[] = trim((string) $message->body_text);
        }

        if ($withLink && $message->message_id) {
            $parts[] = $this->mailLinkMarkdown($message);
        }

        $body = trim(implode("\n\n", $parts));

        if ($target === 'note') {
            $noteText = trim($subject."\n\n".$body);
            $item = QuickCapture::note($user, $householdId, $noteText !== '' ? $noteText : $subject);
        } elseif ($target === 'inbox') {
            $item = QuickCapture::inbox($user, $householdId, $subject);
        } else {
            $target = 'task';
            $item = QuickCapture::task($user, $householdId, $subject);
        }

        if ($item && $target !== 'note' && $body !== '') {
            $item->forceFill(['content' => [...((array) $item->content), 'body' => $body]])->saveQuietly();
        }

        $imported = 0;

        if ($withAttachments && $item && ($message->attachments_meta ?? []) !== []) {
            $imported = $this->importAttachmentsToItem($message, $item);
        }

        $this->markProcessed($message, $target);

        [$label, $url, $done] = match ($target) {
            'note' => [__('Open note'), $item ? route('pages.index', ['item' => $item->id]) : route('pages.index'), __('Saved as a note.')],
            'inbox' => [__('Open inbox'), route('inbox.index'), __('Saved to the inbox.')],
            default => [__('Open task'), $item ? route('tasks.index', ['task' => $item->id]) : route('tasks.index'), __('Added as a task.')],
        };

        if ($imported > 0) {
            $done .= ' '.trans_choice(':count attachment taken over.|:count attachments taken over.', $imported, ['count' => $imported]);
        }

        $this->offerToOpen($done, $label, $url);
    }

    /**
     * A Markdown link that reopens this mail by its stable Message-ID (survives archiving).
     */
    private function mailLinkMarkdown(MailMessage $message): string
    {
        return '[📧 '.__('Open mail').']('.route('mail.index', ['ref' => $message->message_id]).')';
    }

    /**
     * Imports the mail's attachments into the household files and links them to the item, so they
     * can be reused anywhere in the tool. Returns how many were taken over.
     */
    private function importAttachmentsToItem(MailMessage $message, Item $item): int
    {
        $imported = 0;

        foreach (($message->attachments_meta ?? []) as $index => $meta) {
            if (is_array($meta) && $this->importAttachment($message, (int) $index, $meta, $item->id) !== null) {
                $imported++;
            }
        }

        return $imported;
    }

    /**
     * Saves a single attachment into the household files (not tied to an item), so it can be reused
     * anywhere in the tool (embedded in a page, attached to a task, …).
     */
    public function saveAttachmentToFiles(int $id, int $index): void
    {
        $message = $this->openMessageOwned($id);

        if (! $message) {
            return;
        }

        $meta = ($message->attachments_meta ?? [])[$index] ?? null;

        if (! is_array($meta)) {
            $this->flash = __('This attachment is not available.');

            return;
        }

        $extension = strtolower(pathinfo((string) ($meta['name'] ?? ''), PATHINFO_EXTENSION));

        if (! in_array($extension, Attachment::EXTENSIONS, true)) {
            $this->flash = __('This file type cannot be saved to the files.');

            return;
        }

        $attachment = $this->importAttachment($message, $index, $meta, null);

        if ($attachment === null) {
            $this->flash = __('The attachment could not be saved.');

            return;
        }

        $this->offerToOpen(__('Saved to the files.'), __('Open file'), $attachment->url());
    }

    /**
     * Fetches one attachment from the server, validates type/size, virus-scans it when enabled and
     * stores it as a household {@see Attachment} (optionally linked to an item). Null on any failure.
     *
     * @param  array<string, mixed>  $meta
     */
    private function importAttachment(MailMessage $message, int $index, array $meta, ?int $itemId): ?Attachment
    {
        if (! isset($meta['name'], $meta['mime'])) {
            return null;
        }

        $extension = strtolower(pathinfo((string) $meta['name'], PATHINFO_EXTENSION));

        if (! in_array($extension, Attachment::EXTENSIONS, true) || (int) ($meta['size'] ?? 0) > Attachment::MAX_KILOBYTES * 1024) {
            return null;
        }

        $data = $this->fetchAttachment($message, $index, $meta);

        if ($data === null) {
            return null;
        }

        if (VirusScanner::isEnabled()) {
            $scan = app(VirusScanner::class)->scanString($data['content']);

            if ($scan['status'] === VirusScanner::INFECTED || ($scan['status'] === VirusScanner::UNAVAILABLE && config('security.clamav.fail_closed'))) {
                return null;
            }
        }

        $path = 'attachments/'.$this->householdId.'/'.Str::uuid().'.'.$extension;
        Storage::disk(Attachment::DISK)->put($path, $data['content']);

        return Attachment::create([
            'household_id' => (int) $this->householdId,
            'item_id' => $itemId,
            'created_by' => $this->currentUser()->id,
            'path' => $path,
            'original_name' => mb_substr((string) $meta['name'], 0, 255),
            'mime_type' => (string) $meta['mime'],
            'size' => (int) ($meta['size'] ?? 0),
        ]);
    }

    public function toShoppingList(int $id): void
    {
        $message = $this->openMessageOwned($id);

        if (! $message) {
            return;
        }

        $list = \App\Support\Shopping\MyLists::standard(Auth::user(), (int) $this->householdId);
        $lines = collect(preg_split('/\R/u', (string) $message->body_text) ?: [])
            ->map(fn (string $line) => trim((string) preg_replace('/^[\s\-*•·–]+/u', '', $line)))
            ->filter(fn (string $line) => $line !== '' && mb_strlen($line) <= 80)
            ->unique()->take(40);

        foreach ($lines as $line) {
            ShoppingLists::add($list, $line, null, $this->currentUser()->id, ['note' => __('By mail')]);
        }

        $this->markProcessed($message, 'shopping');
        $this->offerToOpen(
            trans_choice(':count item added.|:count items added.', $lines->count(), ['count' => $lines->count()]),
            __('Open shopping list'),
            route('shopping-list.index'),
        );
    }

    /**
     * Shows the "stay in the mail or open what you just created" prompt in the reader.
     */
    private function offerToOpen(string $message, string $label, string $url): void
    {
        $this->created = ['message' => $message, 'label' => $label, 'url' => $url];
    }

    public function openCreated(): void
    {
        if ($this->created !== null) {
            $this->redirect($this->created['url'], navigate: true);
        }
    }

    public function dismissCreated(): void
    {
        $this->created = null;
    }

    private function openMessageOwned(int $id): ?MailMessage
    {
        return $this->ownedMessage($id);
    }

    // ── Client actions on the server (mark / flag / archive / delete) ─
    public function toggleRead(int $id): void
    {
        $message = $this->openMessageOwned($id);

        if (! $message) {
            return;
        }

        $target = ! $message->is_read;

        if ($this->onServer($message, fn (Mailbox $mailbox) => $mailbox->uidStore($message->uid, '\\Seen', $target))) {
            $message->forceFill(['is_read' => $target])->save();
            unset($this->messages, $this->folderTree);
        }
    }

    /**
     * The resolved swipe actions (right/left) for the mail list, plus the raw keys for the settings.
     *
     * @return array<string, mixed>
     */
    #[Computed]
    public function swipe(): array
    {
        $user = $this->currentUser();

        return [
            'right' => MailSwipeActions::resolve($user->mail_swipe_right),
            'left' => MailSwipeActions::resolve($user->mail_swipe_left),
            'rightKey' => $user->mail_swipe_right ?? MailSwipeActions::DEFAULT_RIGHT,
            'leftKey' => $user->mail_swipe_left ?? MailSwipeActions::DEFAULT_LEFT,
        ];
    }

    public function saveSwipe(string $side, string $action): void
    {
        if (in_array($side, ['left', 'right'], true) && MailSwipeActions::exists($action)) {
            $this->currentUser()->update(['mail_swipe_'.$side => $action]);
            unset($this->swipe);
        }
    }

    public function toggleFlag(int $id): void
    {
        $message = $this->openMessageOwned($id);

        if (! $message) {
            return;
        }

        $target = ! $message->is_flagged;

        if ($this->onServer($message, fn (Mailbox $mailbox) => $mailbox->uidStore($message->uid, '\\Flagged', $target))) {
            $message->forceFill(['is_flagged' => $target])->save();
            unset($this->messages);
        }
    }

    public function archive(int $id): void
    {
        $message = $this->openMessageOwned($id);

        if ($message && MailThreads::conversations(collect([$message]))->count() > 1) {
            // One row of the list stands for the whole conversation.
            $next = $this->nextAfter($id);
            $this->archiveMany([$id]);

            if ($this->openId === $id && ! $this->ownedMessage($id)) {
                $this->goOn($next);
            }
        } elseif ($message && $account = $this->accountOf($message)) {
            $this->moveAway($id, $account->archiveFolder(), __('Mail archived.'));
        }
    }

    public function trash(int $id): void
    {
        $this->moveAway($id, self::TRASH_FOLDER, __('Mail moved to the trash.'));
    }

    /**
     * Moves a mail to another server folder and drops the local copy (the next sync re-adds it under
     * the new folder with its new UID). Does nothing when it is already in the target folder.
     */
    private function moveAway(int $id, string $folder, string $success): void
    {
        $message = $this->openMessageOwned($id);

        if (! $message || $message->folder === $folder) {
            return;
        }

        if ($this->onServer($message, fn (Mailbox $mailbox) => $mailbox->uidMove($message->uid, $folder))) {
            $next = $this->nextAfter($id);
            $move = MailTidy::log($message, $folder);
            $message->delete();
            $this->lastMoveId = $message->message_id ? $move->id : null;
            $this->markUndo = null;
            $this->askAlways = null;
            $this->flash = $success;

            if ($this->openId === $id) {
                $this->goOn($next);
            }

            $this->forgetLists();
        }
    }

    /**
     * Runs an action against the mail's folder on the account's IMAP server. Returns whether it
     * succeeded; a failure is reported to the member via the flash message.
     */
    private function onServer(MailMessage $message, \Closure $operation): bool
    {
        $account = $this->accountOf($message);

        if (! $account) {
            return false;
        }

        $mailbox = app(Mailbox::class);

        try {
            $mailbox->open($account->imapConfig(), false);
            $mailbox->selectFolder($message->folder);
            $operation($mailbox);

            return true;
        } catch (\Throwable $exception) {
            report($exception);
            $this->flash = __('The action could not be completed on the server: :error', ['error' => $exception->getMessage()]);

            return false;
        } finally {
            rescue(fn () => $mailbox->logout(), report: false);
        }
    }

    /**
     * Archives one of the open mail's attachments to Paperless. The attachment is not stored
     * locally, so it is re-fetched from the server by the mail's UID, virus-checked and then sent
     * (or queued when the archive is unreachable, via {@see PaperlessUploader}).
     */
    public function toPaperless(int $id, int $index): void
    {
        $message = $this->openMessageOwned($id);

        if (! $message) {
            return;
        }

        $meta = ($message->attachments_meta ?? [])[$index] ?? null;

        if (! $meta || ! in_array($meta['mime'], self::PAPERLESS_TYPES, true)) {
            $this->flash = __('This attachment cannot be archived.');

            return;
        }

        $instance = PaperlessInstance::defaultFor($this->currentUser());

        if (! $instance) {
            $this->flash = __('Connect Paperless first to archive attachments.');

            return;
        }

        $attachment = $this->fetchAttachment($message, $index, $meta);

        if ($attachment === null) {
            $this->flash = __('The attachment could not be fetched from the server.');

            return;
        }

        if (VirusScanner::isEnabled()) {
            $scan = app(VirusScanner::class)->scanString($attachment['content']);

            if ($scan['status'] === VirusScanner::INFECTED || ($scan['status'] === VirusScanner::UNAVAILABLE && config('security.clamav.fail_closed'))) {
                $this->flash = __(':file was not archived (virus check).', ['file' => $meta['name']]);

                return;
            }
        }

        $title = pathinfo($meta['name'], PATHINFO_FILENAME) ?: ((string) $message->subject ?: __('Mail attachment'));

        try {
            $queued = app(PaperlessUploader::class)->store(
                $instance,
                $this->currentUser(),
                (int) $this->householdId,
                $attachment['content'],
                mb_substr($meta['name'], 0, 255),
                mb_substr($title, 0, 255),
            );
        } catch (\Throwable $exception) {
            report($exception);
            $this->flash = __('Archiving failed: :error', ['error' => $exception->getMessage()]);

            return;
        }

        $this->flash = $queued
            ? __(':file is queued for Paperless (the archive is currently unreachable).', ['file' => $meta['name']])
            : __(':file was sent to Paperless.', ['file' => $meta['name']]);
    }

    /**
     * Streams one attachment to the browser as a download (re-fetched from the server by UID).
     */
    public function downloadAttachment(int $id, int $index): ?\Symfony\Component\HttpFoundation\StreamedResponse
    {
        $message = $this->openMessageOwned($id);

        if (! $message) {
            return null;
        }

        $meta = ($message->attachments_meta ?? [])[$index] ?? null;

        if (! $meta) {
            $this->flash = __('This attachment is not available.');

            return null;
        }

        $attachment = $this->fetchAttachment($message, $index, $meta);

        if ($attachment === null) {
            $this->flash = __('The attachment could not be fetched from the server.');

            return null;
        }

        return response()->streamDownload(
            fn () => print ($attachment['content']),
            mb_substr($meta['name'], 0, 255) ?: 'attachment',
            ['Content-Type' => $meta['mime'] ?: 'application/octet-stream'],
        );
    }

    /**
     * Re-fetches one attachment's raw content by the mail's UID (attachments stay on the server).
     * The attachment at the given index must still match the stored meta, otherwise null is returned.
     *
     * @param  array{name: string, mime: string, size: int}  $meta
     * @return array{name: string, mime: string, content: string}|null
     */
    private function fetchAttachment(MailMessage $message, int $index, array $meta): ?array
    {
        $account = $this->accountOf($message);

        if (! $account) {
            return null;
        }

        $mailbox = app(Mailbox::class);

        try {
            $mailbox->open($account->imapConfig(), false);
            $mailbox->selectFolder($message->folder);
            $raw = $mailbox->uidFetch($message->uid)['raw'];
        } catch (\Throwable $exception) {
            report($exception);

            return null;
        } finally {
            rescue(fn () => $mailbox->logout(), report: false);
        }

        if ($raw === '') {
            return null;
        }

        $attachment = MimeMessage::parse($raw)->attachments[$index] ?? null;

        if (! $attachment || $attachment['mime'] !== $meta['mime'] || $attachment['content'] === '') {
            return null;
        }

        return $attachment;
    }
}; ?>

<div class="mx-auto max-w-7xl px-4 py-6">
    <div @class(['mb-4 flex items-center justify-between gap-3', 'max-lg:sr-only' => $this->accounts->isNotEmpty()])>
        <h1 class="flex items-center gap-2 text-xl font-semibold text-gray-900 dark:text-gray-100">
            <x-icon name="envelope" class="h-6 w-6" /> {{ __('Mail') }}
        </h1>
        @if ($this->accounts->isEmpty())
            <button type="button" wire:click="newAccount" class="rounded-lg bg-indigo-600 px-3 py-2 text-sm font-medium text-white hover:bg-indigo-500">+ {{ __('Add mail account') }}</button>
        @endif
    </div>

    @if ($flash)
        @include('mail.partials.flash')
    @endif

    @if ($this->accounts->isEmpty())
        <div class="rounded-xl border border-dashed border-gray-300 p-8 text-center dark:border-gray-700">
            <p class="text-gray-600 dark:text-gray-300">{{ __('No mail account yet. Add your IMAP account or connect Proton via the Proton Bridge.') }}</p>
        </div>
    @else
        <div class="lg:grid lg:grid-cols-[230px_minmax(0,1fr)] lg:items-start lg:gap-5"
            x-data="{ boxes: false, find: false, expanded: @js($this->selectedAccount?->id),
                picking: false, picked: [],
                pick(id) { this.picking = true; this.picked = this.picked.includes(id) ? this.picked.filter((other) => other !== id) : [...this.picked, id]; if (! this.picked.length) this.picking = false },
                pickAll() { this.picked = [...document.querySelectorAll('[data-mail]')].map((row) => Number(row.dataset.mail)).slice(0, {{ $this::PICK_LIMIT }}) },
                pickStop() { this.picking = false; this.picked = [] },
                pickDone(method, ...args) { const ids = this.picked; this.pickStop(); $wire[method](ids, ...args) },
            }" x-init="['group', 'folder', 'selectedAccountId', 'search'].forEach((name) => $wire.$watch(name, () => pickStop()))" x-on:keydown.escape.window="boxes = false">
            {{-- Mailboxes and folders: a rail at the side on large screens, a popup on phones --}}
            <div class="fixed inset-0 z-30 bg-gray-900/40 lg:hidden" x-show="boxes" x-cloak x-transition.opacity x-on:click="boxes = false" aria-hidden="true"></div>
            <nav aria-label="{{ __('Mailboxes') }}" :class="{ 'max-lg:hidden': ! boxes }"
                class="max-lg:hidden max-lg:fixed max-lg:inset-x-0 max-lg:bottom-0 max-lg:z-40 max-lg:max-h-[80dvh] max-lg:overflow-y-auto max-lg:rounded-t-3xl max-lg:bg-white max-lg:p-4 max-lg:pb-[calc(1rem+env(safe-area-inset-bottom))] max-lg:shadow-2xl dark:max-lg:bg-gray-900 lg:sticky lg:top-4 lg:max-h-[calc(100vh-2rem)] lg:overflow-y-auto">
                <div class="mb-2 flex items-center justify-between lg:hidden">
                    <h2 class="text-lg font-semibold text-gray-900 dark:text-gray-100">{{ __('Mailboxes') }}</h2>
                    <button type="button" x-on:click="boxes = false" class="flex h-10 w-10 items-center justify-center text-gray-500 dark:text-gray-400" aria-label="{{ __('Close') }}"><x-icon name="x-mark" class="h-5 w-5" /></button>
                </div>
                @include('mail.folder-tree')
            </nav>

            <div class="min-w-0">
            {{-- Which mailbox is open (on phones this opens the popup), with search, fetching and writing --}}
            @php($canWrite = $this->selectedAccount ? $this->selectedAccount->smtp_host : $this->senders->isNotEmpty())
            @php($tool = 'flex h-11 w-10 shrink-0 items-center justify-center rounded-xl')
            <div @class(['mb-3 flex items-center gap-1 lg:hidden', 'hidden' => $this->openMessage])>
                <button type="button" x-on:click="boxes = true" :aria-expanded="boxes" class="flex min-h-11 min-w-0 flex-1 items-center gap-1.5 rounded-xl border border-gray-200 bg-white px-2.5 text-left dark:border-gray-700 dark:bg-gray-900">
                    @if ($this->selectedAccount)
                        <span class="h-3 w-3 shrink-0 rounded-full" style="background-color: {{ $this->selectedAccount->displayColor() }}" aria-hidden="true"></span>
                        <span class="min-w-0 flex-1 truncate font-medium text-gray-900 dark:text-gray-100">{{ $this->selectedAccount->label }}@if ($folder !== 'INBOX') <span class="font-normal text-gray-500 dark:text-gray-400">· {{ __($folder) }}</span>@endif</span>
                    @else
                        <span class="min-w-0 flex-1 truncate font-medium text-gray-900 dark:text-gray-100">{{ __('All inboxes') }}</span>
                    @endif
                    <x-icon name="chevron-down" class="h-4 w-4 shrink-0 text-gray-500 dark:text-gray-400" />
                </button>
                <button type="button" x-on:click="find = ! find; find && $nextTick(() => $refs.search.focus())" :aria-expanded="find" class="{{ $tool }} text-gray-600 dark:text-gray-300" aria-label="{{ __('Search mail …') }}"><x-icon name="magnifying-glass" class="h-5 w-5" /></button>
                <button type="button" wire:click="syncNow" wire:loading.attr="disabled" wire:target="syncNow" class="{{ $tool }} text-gray-600 dark:text-gray-300" aria-label="{{ __('Sync now') }}"><span wire:loading.class="animate-spin" wire:target="syncNow"><x-icon name="arrow-path" class="h-5 w-5" /></span></button>
                @if ($canWrite)<button type="button" wire:click="compose" class="{{ $tool }} bg-indigo-600 text-white" aria-label="{{ __('New mail') }}"><x-icon name="pencil" class="h-5 w-5" /></button>@endif
            </div>

            <div @class(['mb-3 flex-wrap items-center gap-2 lg:flex', 'max-lg:hidden' => $this->openMessage, 'flex' => ! $this->openMessage]) :class="{ 'max-lg:hidden': (! find && ! $wire.search) || $wire.openId }">
                <button type="button" wire:click="syncNow" wire:loading.attr="disabled" class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm hover:bg-gray-50 max-lg:hidden dark:border-gray-700 dark:hover:bg-gray-800">
                    <span wire:loading.remove wire:target="syncNow">⟳ {{ __('Sync now') }}</span>
                    <span wire:loading wire:target="syncNow">{{ __('Syncing …') }}</span>
                </button>
                @if ($canWrite)
                    <button type="button" wire:click="compose" class="rounded-lg bg-indigo-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-indigo-500 max-lg:hidden">✉️ {{ __('New mail') }}</button>
                @endif
                <input type="search" x-ref="search" wire:model.live.debounce.300ms="search" placeholder="{{ $this->isUnified ? __('Search all mailboxes …') : __('Search mail …') }}" class="min-w-[10rem] flex-1 rounded-lg border-gray-300 text-sm max-lg:min-h-11 dark:border-gray-700 dark:bg-gray-800" />
                @if ($this->selectedAccount?->last_synced_at)
                    <span class="text-xs text-gray-500 dark:text-gray-400 max-lg:hidden">{{ __('Last sync') }}: {{ $this->selectedAccount->last_synced_at->diffForHumans() }}</span>
                @endif
            </div>

            @include('mail.partials.groups')

            @foreach ($this->selectedAccount ? [$this->selectedAccount] : $this->accounts as $account)
                @if ($account->last_error)
                    <div class="mb-3 rounded-lg bg-amber-50 px-4 py-2 text-sm text-amber-800 dark:bg-amber-900/40 dark:text-amber-200" wire:key="error{{ $account->id }}">{{ __('Last error') }}@if ($this->isUnified) ({{ $account->label }})@endif: {{ $account->last_error }}</div>
                @endif
            @endforeach

            {{-- Message list + reader: side by side on desktop, reader replaces the list on mobile --}}
            <div @class(['lg:items-start lg:gap-4', 'lg:grid lg:grid-cols-[300px_minmax(0,1fr)] xl:grid-cols-[360px_minmax(0,1fr)]' => $this->openMessage])>
            {{-- Reader (right pane on desktop) --}}
            @if ($this->openMessage)
                @php($msg = $this->openMessage)
                @php($msgAccount = $this->accounts->firstWhere('id', $msg->mail_account_id))
                <div class="rounded-xl border border-gray-200 bg-white p-5 dark:border-gray-700 dark:bg-gray-900 lg:order-2 lg:sticky lg:top-4 lg:max-h-[calc(100vh-2rem)] lg:overflow-y-auto">
                    <button type="button" wire:click="close" class="mb-3 text-sm text-indigo-600 dark:text-indigo-300 lg:hidden">← {{ __('Back to list') }}</button>
                    @include('mail.partials.marks')
                    <div class="flex items-start gap-3">
                        <span class="mt-0.5 flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-gradient-to-br from-indigo-400 to-indigo-600 text-sm font-semibold text-white">{{ $msg->senderInitials() }}</span>
                        <div class="min-w-0 flex-1">
                            <h2 class="text-lg font-semibold leading-snug text-gray-900 dark:text-gray-100">{{ $msg->subject ?: __('Mail without subject') }}</h2>
                            <p class="mt-0.5 truncate text-sm font-medium text-gray-700 dark:text-gray-200">{{ $msg->fromLabel() }}</p>
                            <p class="text-xs text-gray-500 dark:text-gray-400">@if ($msg->from_name && $msg->from_address){{ $msg->from_address }} · @endif@if ($msg->date){{ $msg->date->isoFormat('LLL') }}@endif</p>
                            @if ($this->accounts->count() > 1 && $msgAccount)
                                <p class="mt-1 flex items-center gap-1.5 text-xs text-gray-500 dark:text-gray-400"><span class="h-2.5 w-2.5 shrink-0 rounded-full" style="background-color: {{ $msgAccount->displayColor() }}" aria-hidden="true"></span>{{ $msgAccount->label }}</p>
                            @endif
                        </div>
                    </div>

                    <div class="mt-4 flex items-center gap-2">
                        @if ($msgAccount?->smtp_host)
                            <button type="button" wire:click="reply({{ $msg->id }})" class="inline-flex min-h-10 items-center gap-1.5 rounded-lg px-3 text-sm font-medium bg-indigo-600 text-white hover:bg-indigo-500">{{ __('Reply') }}</button>
                        @endif
                        @unless ($walking)
                            @if ($msg->folder !== ($msgAccount?->archiveFolder() ?? 'Archive'))
                                <button type="button" wire:click="archive({{ $msg->id }})" wire:loading.attr="disabled" wire:target="archive({{ $msg->id }})" class="inline-flex min-h-10 items-center gap-1.5 rounded-lg px-3 text-sm font-medium text-gray-700 ring-1 ring-gray-300 hover:bg-gray-50 disabled:opacity-50 dark:text-gray-200 dark:ring-gray-600 dark:hover:bg-gray-800"><x-icon name="archive-box" class="size-5" /><span class="max-2xl:sr-only">{{ __('Archive') }}</span></button>
                            @endif
                            <button type="button" wire:click="trash({{ $msg->id }})" wire:loading.attr="disabled" wire:target="trash({{ $msg->id }})" wire:confirm="{{ __('Move this mail to the trash on the server?') }}" class="inline-flex min-h-10 items-center gap-1.5 rounded-lg px-3 text-sm font-medium text-rose-700 ring-1 ring-gray-300 hover:bg-rose-50 disabled:opacity-50 dark:text-rose-300 dark:ring-gray-600 dark:hover:bg-rose-900/40"><x-icon name="trash" class="size-5" /><span class="max-2xl:sr-only">{{ __('Delete') }}</span></button>
                        @endunless
                        <x-more-menu class="ms-auto">
                            @if ($msgAccount?->smtp_host)<x-more-item icon="paper-airplane" wire:click="forward({{ $msg->id }})">{{ __('Forward') }}</x-more-item>@endif
                            <x-more-item icon="check-circle" wire:click="startCreate({{ $msg->id }}, 'task')">{{ __('Make a task') }}</x-more-item>
                            <x-more-item icon="pencil" wire:click="startCreate({{ $msg->id }}, 'note')">{{ __('Make a note') }}</x-more-item>
                            <x-more-item icon="star" wire:click="toggleFlag({{ $msg->id }})">{{ $msg->is_flagged ? __('Remove star') : __('Mark with star') }}</x-more-item>
                            <x-more-item icon="envelope" wire:click="toggleRead({{ $msg->id }})">{{ $msg->is_read ? __('Mark as unread') : __('Mark as read') }}</x-more-item>
                            @if ($msg->body_html)<x-more-item icon="document-text" wire:click="$set('showHtml', {{ $showHtml ? 'false' : 'true' }})">{{ $showHtml ? __('Show as plain text') : __('Show with layout') }}</x-more-item>@endif
                            @if ($msg->unsubscribeUrl())<x-more-item icon="x-mark" :href="$msg->unsubscribeUrl()" target="_blank" rel="noopener noreferrer nofollow">{{ __('Unsubscribe') }}</x-more-item>@endif
                            @if (\App\Support\Mail\MailAdvisor::canAsk($msg))<x-more-item icon="sparkles" wire:click="askAi({{ $msg->id }})"><span class="block">{{ __('Ask the AI') }}</span><span class="block text-xs text-gray-500 dark:text-gray-400">{{ __('Sends only this mail') }}</span></x-more-item>@endif
                        </x-more-menu>
                    </div>

                    @include('mail.partials.advice')

                    @php($mailDates = \App\Support\Mail\MailDates::in($msg, (int) $householdId))
                    @if ($mailDates !== [])
                        <section class="mt-4 rounded-xl bg-indigo-50 px-4 py-3 dark:bg-indigo-900/30" aria-label="{{ __('Dates in this mail') }}" x-data="{ mine: false }">
                            <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 text-sm">
                                <h3 class="font-medium text-indigo-950 dark:text-indigo-100">{{ __('Dates in this mail') }}</h3>
                                <label class="flex min-h-9 items-center gap-2 text-gray-700 dark:text-gray-300"><input type="checkbox" x-model="mine" class="rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600"> {{ __('Only for me') }}</label>
                            </div>
                            <ul class="divide-y divide-indigo-100 text-sm dark:divide-indigo-800/50">
                                @foreach ($mailDates as $row)
                                    <li wire:key="date-{{ $msg->id }}-{{ $row['key'] }}" class="flex items-center gap-3 py-2">
                                        <span class="min-w-0 flex-1"><span class="block break-words font-medium text-gray-900 dark:text-gray-100">{{ $row['title'] }}</span><span class="block text-gray-600 dark:text-gray-300">{{ \Illuminate\Support\Carbon::parse($row['date'])->translatedFormat('D, j. M Y') }}@if ($row['time']), {{ $row['time'] }}@endif</span></span>
                                        @if ($row['taken'])
                                            <span class="shrink-0 text-emerald-700 dark:text-emerald-300">{{ __('In the calendar') }}</span>
                                        @else
                                            <button type="button" x-on:click="$wire.takeDate({{ $msg->id }}, '{{ $row['key'] }}', mine)" class="min-h-10 shrink-0 rounded-lg bg-indigo-600 px-3 font-medium text-white hover:bg-indigo-500">{{ __('Add') }}</button>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        </section>
                    @endif

                    @if ($msg->has_attachments && $msg->attachments_meta)
                        <div class="mt-4">
                            <h3 class="mb-2 text-xs font-medium uppercase text-gray-500 dark:text-gray-400">📎 {{ trans_choice(':count attachment|:count attachments', count($msg->attachments_meta)) }}</h3>
                            <div class="grid gap-2 sm:grid-cols-2">
                                @foreach ($msg->attachments_meta as $index => $attachment)
                                    <div class="flex items-center gap-3 rounded-xl border border-gray-200 bg-gray-50 p-2.5 dark:border-gray-700 dark:bg-gray-800/50" wire:key="att-{{ $msg->id }}-{{ $index }}">
                                        <span class="text-2xl" aria-hidden="true">{{ $msg->attachmentIcon((string) ($attachment['mime'] ?? '')) }}</span>
                                        <div class="min-w-0 flex-1">
                                            <p class="truncate text-sm text-gray-800 dark:text-gray-200" title="{{ $attachment['name'] }}">{{ $attachment['name'] }}</p>
                                            <p class="text-xs text-gray-500 dark:text-gray-400">{{ $msg->humanSize((int) ($attachment['size'] ?? 0)) }}</p>
                                        </div>
                                        <button type="button" wire:click="downloadAttachment({{ $msg->id }}, {{ $index }})" wire:loading.attr="disabled" wire:target="downloadAttachment({{ $msg->id }}, {{ $index }})"
                                            class="shrink-0 rounded-lg border border-gray-300 px-2.5 py-1.5 text-sm hover:bg-gray-100 disabled:opacity-50 dark:border-gray-600 dark:hover:bg-gray-700" title="{{ __('Download') }}" aria-label="{{ __('Download') }}">↓</button>
                                        @if (in_array(strtolower(pathinfo((string) ($attachment['name'] ?? ''), PATHINFO_EXTENSION)), \App\Models\Attachment::EXTENSIONS, true))
                                            <button type="button" wire:click="saveAttachmentToFiles({{ $msg->id }}, {{ $index }})" wire:loading.attr="disabled" wire:target="saveAttachmentToFiles({{ $msg->id }}, {{ $index }})"
                                                class="shrink-0 rounded-lg border border-gray-300 px-2.5 py-1.5 text-sm hover:bg-gray-100 disabled:opacity-50 dark:border-gray-600 dark:hover:bg-gray-700" title="{{ __('Save to files') }}" aria-label="{{ __('Save to files') }}">📁</button>
                                        @endif
                                        @if ($this->paperlessConnected && in_array($attachment['mime'] ?? '', $this::PAPERLESS_TYPES, true))
                                            <button type="button" wire:click="toPaperless({{ $msg->id }}, {{ $index }})" wire:loading.attr="disabled" wire:target="toPaperless({{ $msg->id }}, {{ $index }})"
                                                class="shrink-0 rounded-lg bg-indigo-600 px-2.5 py-1.5 text-xs font-medium text-white hover:bg-indigo-500 disabled:opacity-50" title="{{ __('Archive to Paperless') }}">→ P</button>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    @if ($this->renderedHtml && $this->renderedHtml['blocked'])
                        <button type="button" wire:click="loadRemoteImages" class="mt-3 min-h-9 text-sm text-indigo-600 underline dark:text-indigo-300">{{ __('Load external images') }}</button>
                    @endif

                    @if ($this->renderedHtml)
                        {{-- Fit-to-width reader (like modern mail apps): the mail keeps its own layout but is scaled down to the screen width, so tables are never broken and nothing is cut off sideways. The frame reports its scaled height, so it grows with the content and has no separate scrollbar. --}}
                        {{-- Reader like modern mail apps: an isolated iframe with NO scripts (XSS-safe), but
                             same-origin so the parent page can measure and fit the mail. Scripts never run
                             in the frame; the parent (Alpine) scales a too-wide mail to the width and sets
                             the exact height – reliable on iOS, where an in-frame script would not run. --}}
                        @php($mailStyle = 'html{-webkit-text-size-adjust:100%;margin:0;padding:0}body{margin:0;padding:0;font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;font-size:16px;line-height:1.5;color:#111;background:#fff;overflow-x:hidden}#e11mail{transform-origin:top left}img,video{max-width:100%;height:auto}a{color:#4f46e5}')
                        @php($srcdoc = '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><base target="_blank"><style>'.$mailStyle.'</style></head><body><div id="e11mail">'.$this->renderedHtml['html'].'</div></body></html>')
                        <div class="-mx-5 mt-4" wire:key="html-wrap-{{ $msg->id }}-{{ $loadImages ? '1' : '0' }}"
                            x-data="{
                                h: 0,
                                fit() {
                                    try {
                                        const f = $refs.frame; const doc = f.contentDocument; if (! doc) return;
                                        const body = doc.body; const c = doc.getElementById('e11mail'); if (! c) return;
                                        // Reset any earlier fit so measurements are of the natural layout.
                                        c.style.transform = 'none'; c.style.width = ''; body.style.height = ''; body.style.overflow = '';
                                        const vw = f.clientWidth; const cw = Math.max(c.scrollWidth, c.offsetWidth);
                                        const s = (cw > vw + 1 && cw > 0) ? vw / cw : 1;
                                        if (s < 1) { c.style.width = cw + 'px'; }
                                        const naturalH = Math.max(c.offsetHeight, c.scrollHeight);
                                        if (s < 1) { c.style.transform = 'scale(' + s + ')'; }
                                        const h = Math.ceil(naturalH * s);
                                        // transform:scale does not shrink the layout box, so pin the body to the scaled
                                        // height (and clip the leftover) – otherwise the frame scrolls internally.
                                        body.style.height = h + 'px'; body.style.overflow = 'hidden';
                                        this.h = Math.min(Math.max(h, 80), 40000);
                                    } catch (e) {}
                                },
                                boot() {
                                    this.fit();
                                    try {
                                        const doc = $refs.frame.contentDocument;
                                        doc.querySelectorAll('img').forEach((i) => i.addEventListener('load', () => this.fit()));
                                        // Re-fit on every layout change inside the mail (e.g. images loading via the
                                        // button), so it never flashes the un-fitted state. Guarded against a loop.
                                        if (window.ResizeObserver) {
                                            this._ro = new ResizeObserver(() => {
                                                if (this._busy) return;
                                                this._busy = true;
                                                requestAnimationFrame(() => { this.fit(); this._busy = false; });
                                            });
                                            this._ro.observe(doc.body);
                                        }
                                    } catch (e) {}
                                    [200, 800, 2000].forEach((t) => setTimeout(() => this.fit(), t));
                                },
                            }"
                            x-init="window.addEventListener('resize', () => fit())">
                            <iframe x-ref="frame" x-on:load="boot()" :style="h ? 'height:' + h + 'px' : ''" wire:key="html-{{ $msg->id }}-{{ $loadImages ? '1' : '0' }}"
                                sandbox="allow-same-origin allow-popups allow-popups-to-escape-sandbox" referrerpolicy="no-referrer"
                                srcdoc="{{ $srcdoc }}"
                                class="block w-full bg-white"
                                x-bind:class="h ? '' : 'h-[70vh]'"></iframe>
                        </div>
                    @else
                        <div class="mt-4 max-w-prose whitespace-pre-wrap break-words text-sm leading-relaxed text-gray-800 dark:text-gray-200">{{ $msg->body_text ?: __('(No text content.)') }}</div>
                    @endif


                    <div class="mt-5 border-t border-gray-100 pt-2 dark:border-gray-800">
                    @include('mail.partials.message-group')
                    @if ($msg->folder === 'Sent' && $msg->message_id)
                        @php($wait = $this->waits->first(fn ($wait) => $wait->mail_account_id === $msg->mail_account_id && $wait->message_id === trim((string) $msg->message_id, '<> ')))
                        <div class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-1 rounded-xl bg-gray-50 px-4 py-2 text-sm dark:bg-gray-800/60">
                            @if ($wait)
                                <span class="min-w-0 flex-1 basis-40">⏳ {{ __('Waiting for an answer') }} · {{ __('Reminder on :date', ['date' => $wait->remind_at->isoFormat('dd, D. MMM')]) }}</span>
                                <button type="button" wire:click="endWait({{ $wait->id }})" class="min-h-9 underline">{{ __('Stop') }}</button>
                            @else
                                <span class="min-w-0 basis-full sm:basis-auto">⏳ {{ __('Remind me if nobody answers') }}</span>
                                @foreach (\App\Support\Mail\MailWaits::DAYS as $days)<button type="button" wire:click="waitFor({{ $msg->id }}, {{ $days }})" class="min-h-9 text-indigo-600 underline dark:text-indigo-300">{{ trans_choice('after :count day|after :count days', $days) }}</button>@endforeach
                            @endif
                        </div>
                    @endif

                    @php($unsubscribeUrl = $msg->unsubscribeUrl())
                    @if ($unsubscribeUrl)
                        <div class="mt-4 flex flex-wrap items-center gap-2 rounded-xl bg-gray-50 px-4 py-2.5 text-sm dark:bg-gray-800/60">
                            <span class="text-gray-600 dark:text-gray-300">📪 {{ __('This message was sent from a mailing list.') }}</span>
                            <a href="{{ $unsubscribeUrl }}" target="_blank" rel="noopener noreferrer nofollow" class="ms-auto shrink-0 rounded-lg bg-white px-3 py-1.5 text-sm font-medium text-indigo-700 ring-1 ring-gray-300 hover:bg-gray-50 dark:bg-gray-900 dark:text-indigo-300 dark:ring-gray-600">{{ __('Unsubscribe') }}</a>
                        </div>
                    @endif
                    </div>

                    <div class="mt-4 flex flex-wrap gap-2">
                        <span class="self-center text-xs font-medium text-gray-500 dark:text-gray-400">{{ __('Use in the tool') }}:</span>
                        <button type="button" wire:click="startCreate({{ $msg->id }}, 'task')" class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm hover:bg-gray-50 dark:border-gray-700 dark:hover:bg-gray-800">✅ {{ __('Task') }}</button>
                        <button type="button" wire:click="startCreate({{ $msg->id }}, 'note')" class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm hover:bg-gray-50 dark:border-gray-700 dark:hover:bg-gray-800">📝 {{ __('Note') }}</button>
                        <button type="button" wire:click="startCreate({{ $msg->id }}, 'inbox')" class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm hover:bg-gray-50 dark:border-gray-700 dark:hover:bg-gray-800">📥 {{ __('Inbox') }}</button>
                        <button type="button" wire:click="toShoppingList({{ $msg->id }})" class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm hover:bg-gray-50 dark:border-gray-700 dark:hover:bg-gray-800">🛒 {{ __('Shopping list') }}</button>
                        @if ($msg->processed_as)
                            <span class="self-center text-xs text-emerald-600 dark:text-emerald-300">✓ {{ __('Already taken over') }}</span>
                        @endif
                    </div>

                    {{-- Create-from-mail chooser: pick what to carry over --}}
                    @if ($creatingFromId === $msg->id)
                        <div class="mt-3 rounded-xl border border-indigo-200 bg-indigo-50/60 p-4 dark:border-indigo-800 dark:bg-indigo-900/20" wire:key="create-{{ $msg->id }}">
                            <p class="text-sm font-medium text-gray-800 dark:text-gray-100">{{ __('Create from this mail') }}</p>
                            <div class="mt-2 flex flex-wrap gap-1.5">
                                @foreach (['task' => '✅ '.__('Task'), 'note' => '📝 '.__('Note'), 'inbox' => '📥 '.__('Inbox')] as $key => $lbl)
                                    <button type="button" wire:click="$set('createTarget', '{{ $key }}')" @class(['rounded-full px-3 py-1 text-sm', 'bg-indigo-600 text-white' => $createTarget === $key, 'bg-white text-gray-700 ring-1 ring-gray-300 dark:bg-gray-800 dark:text-gray-200 dark:ring-gray-600' => $createTarget !== $key])>{{ $lbl }}</button>
                                @endforeach
                            </div>
                            <div class="mt-3 space-y-2">
                                <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-200"><input type="checkbox" wire:model="createWithText" class="rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600"> {{ __('Take over the text') }}</label>
                                @if ($msg->has_attachments)
                                    <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-200"><input type="checkbox" wire:model="createWithAttachments" class="rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600"> {{ __('Take over attachments (into the files)') }}</label>
                                @endif
                                <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-200"><input type="checkbox" wire:model="createWithLink" class="rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600"> {{ __('Link to the mail (keeps working after archiving)') }}</label>
                            </div>
                            <div class="mt-3 flex gap-2">
                                <button type="button" wire:click="confirmCreate" wire:loading.attr="disabled" wire:target="confirmCreate" class="rounded-lg bg-indigo-600 px-4 py-1.5 text-sm font-medium text-white hover:bg-indigo-500 disabled:opacity-50">
                                    <span wire:loading.remove wire:target="confirmCreate">{{ __('Create') }}</span>
                                    <span wire:loading wire:target="confirmCreate">{{ __('Creating …') }}</span>
                                </button>
                                <button type="button" wire:click="cancelCreate" class="rounded-lg border border-gray-300 px-4 py-1.5 text-sm hover:bg-gray-50 dark:border-gray-700 dark:hover:bg-gray-800">{{ __('Cancel') }}</button>
                            </div>
                        </div>
                    @endif

                    @if ($this->created)
                        <div class="mt-3 flex flex-wrap items-center gap-2 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm dark:border-emerald-800 dark:bg-emerald-900/30">
                            <span class="font-medium text-emerald-800 dark:text-emerald-200">✓ {{ $this->created['message'] }}</span>
                            <span class="text-emerald-700 dark:text-emerald-300">{{ __('Open it and keep editing, or stay in the mail?') }}</span>
                            <span class="ms-auto flex gap-2">
                                <button type="button" wire:click="openCreated" class="rounded-lg bg-emerald-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-emerald-500">{{ $this->created['label'] }} →</button>
                                <button type="button" wire:click="dismissCreated" class="rounded-lg border border-emerald-300 px-3 py-1.5 text-sm text-emerald-800 hover:bg-emerald-100 dark:border-emerald-700 dark:text-emerald-200 dark:hover:bg-emerald-900/50">{{ __('Stay in the mail') }}</button>
                            </span>
                        </div>
                    @endif

                    @if ($this->threadSiblings->isNotEmpty())
                        <div class="mt-5 border-t border-gray-100 pt-4 dark:border-gray-800">
                            <h3 class="mb-2 text-xs font-medium uppercase text-gray-500 dark:text-gray-400">{{ __('Conversation') }} ({{ $this->threadSiblings->count() + 1 }})</h3>
                            <div class="space-y-1">
                                @foreach ($this->threadSiblings as $sibling)
                                    <button type="button" wire:key="sib{{ $sibling->id }}" wire:click="open({{ $sibling->id }})" class="flex w-full items-center gap-2 rounded-lg px-2 py-1.5 text-left text-sm hover:bg-gray-50 dark:hover:bg-gray-800">
                                        <span class="w-36 shrink-0 truncate text-gray-600 dark:text-gray-300">{{ $sibling->fromLabel() }}</span>
                                        <span class="flex-1 truncate text-gray-500 dark:text-gray-400">{{ \Illuminate\Support\Str::limit((string) $sibling->body_text, 60) }}</span>
                                        <span class="shrink-0 text-xs text-gray-500 dark:text-gray-400">{{ $sibling->date?->isoFormat('DD.MM.') }}</span>
                                    </button>
                                @endforeach
                            </div>
                        </div>
                    @endif
                </div>
            @endif

            {{-- Message list (left pane); hidden on mobile while a mail is open --}}
            <div @class(['min-w-0 lg:order-1', 'hidden lg:block' => $this->openMessage])>
                {{-- Drafts --}}
                @if ($this->senders->isNotEmpty() && $this->drafts->isNotEmpty())
                    <div class="mb-3 rounded-xl border border-gray-200 p-3 dark:border-gray-700">
                        <h3 class="mb-2 text-xs font-medium uppercase text-gray-500 dark:text-gray-400">📝 {{ __('Drafts') }} ({{ $this->drafts->count() }})</h3>
                        <div class="space-y-1">
                            @foreach ($this->drafts as $draft)
                                <div class="flex items-center gap-2" wire:key="draft{{ $draft->id }}">
                                    <button type="button" wire:click="loadDraft({{ $draft->id }})" class="flex-1 truncate rounded-lg px-2 py-1.5 text-left text-sm text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-800">
                                        {{ $draft->previewLabel() }}
                                        <span class="text-xs text-gray-500 dark:text-gray-400">· {{ $draft->updated_at?->isoFormat('DD.MM. HH:mm') }}</span>
                                    </button>
                                    <button type="button" aria-label="{{ __('Delete') }}" wire:click="deleteDraft({{ $draft->id }})" class="shrink-0 px-2 text-gray-500 dark:text-gray-400 hover:text-rose-600">🗑️</button>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif

                {{-- Tailwind safelist for the dynamic swipe-action backgrounds --}}
                <span class="hidden bg-emerald-600 bg-sky-600 bg-gray-500 bg-teal-600 bg-amber-500 bg-red-600 bg-indigo-500 bg-yellow-500 bg-gray-400"></span>

                @include('mail.partials.pick-bar')

                {{-- List --}}
                @if ($this->messages['rows']->isEmpty())
                    <div class="rounded-xl border border-dashed border-gray-300 p-8 text-center text-gray-500 dark:border-gray-700">{{ $this->isGrouped && array_sum(array_column($this->groups, 'total')) > 0 ? __('Nothing here – all done.') : ($folder === \App\Support\Mail\MailThreads::SNOOZED ? __('No mail is put aside.') : __('No mails yet – use “Sync now”.')) }}</div>
                @else
                    @php($sr = $this->swipe['right'])
                    @php($sl = $this->swipe['left'])
                    <div class="divide-y divide-gray-100 overflow-clip rounded-xl border border-gray-200 dark:divide-gray-800 dark:border-gray-700">
                        @foreach ($this->messages['rows'] as $row)
                            @php($message = $row['message'])
                            @php($box = $this->isUnified ? $this->accounts->firstWhere('id', $message->mail_account_id) : null)
                            @php($preview = $this->messages['previews'][$message->id] ?? '')
                            <div wire:key="m{{ $message->id }}" data-mail="{{ $message->id }}" class="group/row relative" x-data="{ quick: false }">
                            <div
                                x-data="e11Swipe({
                                    onRight: {{ $sr['method'] ? '() => $wire.'.$sr['method'].'('.$message->id.')' : 'null' }},
                                    leaveOnRight: {{ $sr['leave'] ? 'true' : 'false' }},
                                    onLeft: {{ $sl['method'] ? '() => $wire.'.$sl['method'].'('.$message->id.')' : 'null' }},
                                    leaveOnLeft: {{ $sl['leave'] ? 'true' : 'false' }},
                                })"
                                class="relative overflow-hidden">
                                <div class="absolute inset-0 flex items-center justify-between px-4 text-sm font-medium text-white" aria-hidden="true" :class="dx > 0 ? '{{ $sr['bg'] }}' : (dx < 0 ? '{{ $sl['bg'] }}' : '')">
                                    <span x-show="dx > 0">{{ trim($sr['icon'].' '.$sr['label']) }}</span>
                                    <span x-show="dx < 0" class="ml-auto">{{ trim($sl['label'].' '.$sl['icon']) }}</span>
                                </div>
                                <button type="button" x-on:click="picking ? pick({{ $message->id }}) : $wire.open({{ $message->id }})" :aria-pressed="picking ? picked.includes({{ $message->id }}) : null"
                                    x-ref="content" style="touch-action: pan-y"
                                    x-on:pointerdown="start($event)" x-on:pointermove="move($event)" x-on:pointerup="end()" x-on:pointercancel="end()"
                                    :class="{ 'opacity-40': leaving }"
                                    class="relative flex w-full items-start gap-3 px-3 py-3 text-left transition-opacity duration-300 hover:bg-gray-50 dark:hover:bg-gray-800 {{ $message->is_read ? 'bg-white dark:bg-gray-900' : 'bg-indigo-50/40 dark:bg-indigo-900/10' }}">
                                    {{-- Shared inbox: a strip in the account's colour, its name below --}}
                                    @if ($box)<span class="absolute inset-y-0 start-0 w-1" style="background-color: {{ $box->displayColor() }}" aria-hidden="true"></span>@endif
                                    {{-- A tap on the picture picks the mail, like in other mail apps --}}
                                    <span x-on:click.stop="pick({{ $message->id }})" title="{{ __('Select mails') }}" class="relative mt-0.5 flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-gradient-to-br from-indigo-400 to-indigo-600 text-xs font-semibold text-white after:absolute after:-inset-2">
                                        <span x-show="! picking">{{ $message->senderInitials() }}</span>
                                        <span x-show="picking" x-cloak class="absolute inset-0 flex items-center justify-center rounded-full border-2 border-indigo-600" :class="picked.includes({{ $message->id }}) ? 'bg-indigo-600' : 'bg-white dark:bg-gray-900'"><span x-show="picked.includes({{ $message->id }})"><x-icon name="check" class="h-5 w-5" /></span></span>
                                        @unless ($message->is_read)<span class="absolute -right-0.5 -top-0.5 h-2.5 w-2.5 rounded-full border-2 border-white bg-indigo-500 dark:border-gray-900"></span>@endunless
                                    </span>
                                    <span class="min-w-0 flex-1">
                                        <span @class(['flex items-center gap-2', 'pe-9' => $message->folder === 'INBOX'])>
                                            <span class="min-w-0 flex-1 truncate text-sm {{ $message->is_read ? 'text-gray-700 dark:text-gray-300' : 'font-semibold text-gray-900 dark:text-gray-100' }}">{{ $message->fromLabel() }}</span>
                                            @if ($message->woken_at)<span class="shrink-0 rounded-full bg-teal-100 px-1.5 text-[0.6875rem] text-teal-800 dark:bg-teal-900/50 dark:text-teal-200">⏰ {{ __('Back again') }}</span>@endif
                                            @if ($message->snoozed_until?->isFuture())<span class="shrink-0 rounded-full bg-teal-100 px-1.5 text-[0.6875rem] text-teal-800 dark:bg-teal-900/50 dark:text-teal-200">⏰ {{ $message->snoozed_until->isoFormat('dd D.M. LT') }}</span>@endif
                                            @if ($message->mark === \App\Enums\MailMark::Todo && $message->task?->done)<span class="shrink-0 rounded-full bg-emerald-100 px-1.5 text-[0.6875rem] text-emerald-800 dark:bg-emerald-900/50 dark:text-emerald-200">✓ {{ __('Task done') }}</span>@endif
                                            @if ($message->is_flagged)<span class="shrink-0 text-xs">⭐</span>@endif
                                            @if ($message->has_attachments)<span class="shrink-0 text-xs text-gray-500 dark:text-gray-400">📎</span>@endif
                                            @if ($message->processed_as && $message->mark !== \App\Enums\MailMark::Todo)<span class="shrink-0 text-xs text-emerald-500" title="{{ __('Already taken over') }}">✓</span>@endif
                                            @if ($row['count'] > 1)<span class="shrink-0 rounded-full bg-gray-200 px-1.5 text-xs text-gray-600 dark:bg-gray-700 dark:text-gray-300">{{ $row['count'] }}</span>@endif
                                            <span class="shrink-0 text-xs text-gray-500 dark:text-gray-400">{{ $message->date?->isoFormat('DD.MM.') }}</span>
                                        </span>
                                        <span class="mt-0.5 block truncate text-sm {{ $message->is_read ? 'text-gray-600 dark:text-gray-400' : 'font-medium text-gray-900 dark:text-gray-100' }}">
                                            {{ $message->subject ?: __('Mail without subject') }}
                                            @if (trim($this->search) !== '')<span class="ms-1 rounded-full bg-gray-100 px-1.5 text-[0.6875rem] text-gray-500 dark:bg-gray-800 dark:text-gray-400">{{ __($message->folder) }}</span>@endif
                                        </span>
                                        @if ($preview !== '')<span class="mt-0.5 block truncate text-xs text-gray-500 dark:text-gray-400">{{ $preview }}</span>@endif
                                        @if ($box)<span class="mt-1 flex items-center gap-1.5 text-xs text-gray-500 dark:text-gray-400"><span class="h-2 w-2 shrink-0 rounded-full" style="background-color: {{ $box->displayColor() }}" aria-hidden="true"></span><span class="truncate">{{ $box->label }}</span></span>@endif
                                    </span>
                                </button>
                            </div>
                            @if ($message->folder === 'INBOX')<div x-show="! picking">@include('mail.partials.quick-marks')</div>@endif
                            </div>
                        @endforeach
                    </div>
                    @if ($this->messages['more'])
                        <button type="button" wire:click="showMore" wire:loading.attr="disabled" class="mt-3 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm hover:bg-gray-50 dark:border-gray-700 dark:hover:bg-gray-800">{{ __('Load older mails') }}</button>
                    @endif
                @endif
            </div>{{-- /message list (left pane) --}}
            </div>{{-- /list + reader grid --}}
            </div>{{-- /list side --}}
        </div>{{-- /mailboxes + list --}}
    @endif

    @if ($sorting)
        @include('mail.partials.sorting')
    @endif

    {{-- Compose dialog --}}
    @if ($showWaits)
        @include('mail.partials.waits')
    @endif

    @if ($showCompose)
        <div class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-black/40 p-4" wire:key="compose">
            <div class="mt-8 w-full max-w-xl rounded-xl bg-white p-5 shadow-xl dark:bg-gray-900">
                <div class="mb-3 flex items-center justify-between">
                    <h2 class="text-lg font-semibold text-gray-900 dark:text-gray-100">✉️ {{ __('New mail') }}</h2>
                    <button type="button" wire:click="$set('showCompose', false)" class="text-gray-500 dark:text-gray-400 hover:text-gray-600">✕</button>
                </div>

                <div class="space-y-3">
                    @if ($this->senders->count() > 1)
                        <div>
                            <label for="compose-from" class="block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('From') }}</label>
                            <select id="compose-from" wire:change="sendFrom($event.target.value)" class="mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-800">
                                @foreach ($this->senders as $sender)
                                    <option value="{{ $sender->id }}" @selected($composeAccountId === $sender->id)>{{ $sender->label }} ({{ $sender->username }})</option>
                                @endforeach
                            </select>
                        </div>
                    @endif
                    <div>
                        <label class="block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('To') }}</label>
                        <input type="text" wire:model="composeTo" class="mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-800" placeholder="name@example.com, …" />
                        @error('composeTo')<span class="text-xs text-red-600">{{ $message }}</span>@enderror
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('Cc') }}</label>
                            <input type="text" wire:model="composeCc" class="mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-800" placeholder="{{ __('optional') }}" />
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('Bcc') }}</label>
                            <input type="text" wire:model="composeBcc" class="mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-800" placeholder="{{ __('optional') }}" />
                        </div>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('Subject') }}</label>
                        <input type="text" wire:model="composeSubject" class="mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-800" />
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('Message') }}</label>
                        <textarea wire:model="composeBody" rows="10" class="mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-800"></textarea>
                        @error('composeBody')<span class="text-xs text-red-600">{{ $message }}</span>@enderror
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('Attachments') }} <span class="text-xs text-gray-500 dark:text-gray-400">({{ __('max. 5, 10 MB each') }})</span></label>
                        <input type="file" wire:model="composeAttachments" multiple class="mt-1 w-full text-sm text-gray-600 file:mr-3 file:rounded-lg file:border-0 file:bg-gray-100 file:px-3 file:py-1.5 file:text-sm dark:text-gray-300 dark:file:bg-gray-800" />
                        <div wire:loading wire:target="composeAttachments" class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Uploading …') }}</div>
                        @if (count($composeAttachments))
                            <ul class="mt-2 space-y-1">
                                @foreach ($composeAttachments as $index => $file)
                                    <li class="flex items-center justify-between rounded-lg bg-gray-50 px-2 py-1 text-xs text-gray-600 dark:bg-gray-800 dark:text-gray-300">
                                        <span class="truncate">📎 {{ $file->getClientOriginalName() }}</span>
                                        <button type="button" wire:click="removeAttachment({{ $index }})" class="ml-2 shrink-0 text-gray-500 dark:text-gray-400 hover:text-rose-600">✕</button>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                </div>

                <label class="mt-3 flex flex-wrap items-center gap-x-3 gap-y-1 text-sm font-medium text-gray-700 dark:text-gray-200">⏳ {{ __('Remind me if nobody answers') }}
                    <select wire:model="composeWait" class="rounded-lg border-gray-300 text-sm font-normal dark:border-gray-700 dark:bg-gray-800"><option value="">{{ __('No') }}</option>@foreach (\App\Support\Mail\MailWaits::DAYS as $days)<option value="{{ $days }}">{{ trans_choice('after :count day|after :count days', $days) }}</option>@endforeach</select>
                </label>

                <div class="e11-actions mt-5 flex items-center justify-between gap-2">
                    <button type="button" wire:click="saveDraft" wire:loading.attr="disabled" wire:target="saveDraft" class="rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-600 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-gray-800">
                        💾 {{ __('Save draft') }}
                    </button>
                    <div class="flex items-center gap-2">
                        <button type="button" wire:click="$set('showCompose', false)" class="rounded-lg px-3 py-2 text-sm text-gray-500">{{ __('Cancel') }}</button>
                        <button type="button" wire:click="sendMail" wire:loading.attr="disabled" wire:target="sendMail,composeAttachments" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-500 disabled:opacity-50">
                            <span wire:loading.remove wire:target="sendMail">{{ __('Send') }}</span>
                            <span wire:loading wire:target="sendMail">{{ __('Sending …') }}</span>
                        </button>
                    </div>
                </div>
            </div>
        </div>
    @endif

    {{-- Account form dialog --}}
    @if ($showAccountForm)
        <div class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-black/40 p-4" wire:key="account-form">
            <div class="mt-8 w-full max-w-lg rounded-xl bg-white p-5 shadow-xl dark:bg-gray-900">
                <div class="mb-3 flex items-center justify-between">
                    <h2 class="text-lg font-semibold text-gray-900 dark:text-gray-100">{{ $editingAccountId ? __('Mail account') : __('Add mail account') }}</h2>
                    <button type="button" wire:click="$set('showAccountForm', false)" class="text-gray-500 dark:text-gray-400 hover:text-gray-600">✕</button>
                </div>

                <div class="mb-3 flex flex-wrap gap-2">
                    <button type="button" wire:click="applyProtonPreset" class="rounded-lg border border-indigo-300 bg-indigo-50 px-3 py-1.5 text-sm text-indigo-700 dark:border-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-200">🛡️ {{ __('Proton (Bridge) preset') }}</button>
                </div>

                <div class="space-y-3">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('Name') }}</label>
                        <input type="text" wire:model="aLabel" class="mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-800" placeholder="Proton privat" />
                        @error('aLabel')<span class="text-xs text-red-600">{{ $message }}</span>@enderror
                    </div>
                    <fieldset>
                        <legend class="block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('Colour') }} <span class="text-xs text-gray-500 dark:text-gray-400">({{ __('marks its mails in the shared inbox') }})</span></legend>
                        <div class="mt-1 flex flex-wrap items-center gap-2">
                            @foreach (MailAccount::COLORS as $color)
                                <button type="button" wire:click="$set('aColor', '{{ $color }}')" aria-label="{{ __('Colour') }} {{ $loop->iteration }}" aria-pressed="{{ $aColor === $color ? 'true' : 'false' }}"
                                    class="h-9 w-9 rounded-full ring-offset-2 dark:ring-offset-gray-900 {{ $aColor === $color ? 'ring-2 ring-gray-900 dark:ring-white' : '' }}" style="background-color: {{ $color }}"></button>
                            @endforeach
                            <input type="color" wire:model.live="aColor" aria-label="{{ __('Own colour') }}" title="{{ __('Own colour') }}" class="h-9 w-12 cursor-pointer rounded-lg border border-gray-300 bg-transparent p-1 dark:border-gray-700" />
                        </div>
                        @error('aColor')<span class="text-xs text-red-600">{{ $message }}</span>@enderror
                    </fieldset>
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('IMAP server') }}</label>
                            <input type="text" wire:model="aImapHost" class="mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-800" placeholder="127.0.0.1" />
                            @error('aImapHost')<span class="text-xs text-red-600">{{ $message }}</span>@enderror
                        </div>
                        <div class="grid grid-cols-2 gap-2">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('Port') }}</label>
                                <input type="number" wire:model="aImapPort" class="mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-800" />
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('Security') }}</label>
                                <select wire:model="aImapEncryption" class="mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-800">
                                    <option value="ssl">SSL</option>
                                    <option value="tls">STARTTLS</option>
                                    <option value="none">{{ __('None') }}</option>
                                </select>
                            </div>
                        </div>
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('User name') }}</label>
                            <input type="text" wire:model="aUsername" autocomplete="off" class="mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-800" placeholder="name@proton.me" />
                            @error('aUsername')<span class="text-xs text-red-600">{{ $message }}</span>@enderror
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('Password') }} @if($editingAccountId)<span class="text-xs text-gray-500 dark:text-gray-400">({{ __('leave empty to keep') }})</span>@endif</label>
                            <input type="password" wire:model="aPassword" autocomplete="new-password" class="mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-800" placeholder="••••••••" />
                            @error('aPassword')<span class="text-xs text-red-600">{{ $message }}</span>@enderror
                        </div>
                    </div>

                    <details class="text-sm text-gray-600 dark:text-gray-300">
                        <summary class="cursor-pointer">{{ __('SMTP (for sending – later)') }}</summary>
                        <div class="mt-2 grid grid-cols-2 gap-3">
                            <input type="text" wire:model="aSmtpHost" class="rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-800" placeholder="{{ __('SMTP server') }}" />
                            <div class="grid grid-cols-2 gap-2">
                                <input type="number" wire:model="aSmtpPort" class="rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-800" placeholder="{{ __('Port') }}" />
                                <select wire:model="aSmtpEncryption" class="rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-800">
                                    <option value="ssl">SSL</option>
                                    <option value="tls">STARTTLS</option>
                                    <option value="none">{{ __('None') }}</option>
                                </select>
                            </div>
                        </div>
                    </details>

                    <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-200">
                        <input type="checkbox" wire:model="aValidateCert" class="rounded" /> {{ __('Validate TLS certificate (off for Proton Bridge)') }}
                    </label>

                    <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-200">
                        <input type="checkbox" wire:model="aNotify" class="rounded" /> {{ __('Notify me about new mail') }}
                    </label>

                    <div>
                        <label class="block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('Signature') }} <span class="text-xs text-gray-500 dark:text-gray-400">({{ __('appended to new mails') }})</span></label>
                        <textarea wire:model="aSignature" rows="3" class="mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-800" placeholder="{{ __('e.g. your name') }}"></textarea>
                    </div>

                    @if ($testMessage)
                        <div class="rounded-lg px-3 py-2 text-sm {{ $testOk ? 'bg-emerald-50 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-200' : 'bg-red-50 text-red-700 dark:bg-red-900/40 dark:text-red-200' }}">
                            {{ $testOk ? '✓ ' : '✕ ' }}{{ $testMessage }}
                        </div>
                    @endif
                </div>

                <div class="mt-5 flex flex-wrap items-center justify-between gap-2">
                    <div class="flex gap-2">
                        <button type="button" wire:click="testConnection" wire:loading.attr="disabled" class="rounded-lg border border-gray-300 px-3 py-2 text-sm hover:bg-gray-50 dark:border-gray-700 dark:hover:bg-gray-800">
                            <span wire:loading.remove wire:target="testConnection">{{ __('Test connection') }}</span>
                            <span wire:loading wire:target="testConnection">{{ __('Testing …') }}</span>
                        </button>
                        @if ($editingAccountId)
                            <button type="button" wire:click="deleteAccount({{ $editingAccountId }})" wire:confirm="{{ __('Remove this mail account and its synced mails?') }}" class="rounded-lg px-3 py-2 text-sm text-red-600 hover:bg-red-50 dark:hover:bg-red-900/30">{{ __('Remove') }}</button>
                        @endif
                    </div>
                    <div class="flex gap-2">
                        <button type="button" wire:click="$set('showAccountForm', false)" class="rounded-lg px-3 py-2 text-sm text-gray-500">{{ __('Cancel') }}</button>
                        <button type="button" wire:click="saveAccount" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-500">{{ __('Save') }}</button>
                    </div>
                </div>
            </div>
        </div>
    @endif
</div>
