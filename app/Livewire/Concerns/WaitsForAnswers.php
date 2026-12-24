<?php

namespace App\Livewire\Concerns;

use App\Models\MailMessage;
use App\Models\MailWait;
use App\Support\Mail\MailWaits;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * Sent mails that still need an answer: started while writing or from the sent mail, with a reminder
 * and a prepared follow-up.
 */
trait WaitsForAnswers
{
    /** Days until the reminder for the mail being written; empty for none. */
    public string $composeWait = '';

    /** The wait the mail being written follows up on. */
    #[Locked]
    public ?int $composeWaitId = null;

    public bool $showWaits = false;

    /**
     * @return Collection<int, MailWait>
     */
    #[Computed]
    public function waits(): Collection
    {
        return MailWait::query()->forUser($this->currentUser(), (int) $this->householdId)->with('account')->orderBy('remind_at')->limit(200)->get()->toBase();
    }

    public function openWaits(): void
    {
        $this->showWaits = true;
    }

    public function closeWaits(): void
    {
        $this->showWaits = false;
    }

    /**
     * Waits for the answer to a mail that was already sent.
     */
    public function waitFor(int $id, int $days): void
    {
        $message = $this->ownedMessage($id);
        $account = $message ? $this->accountOf($message) : null;

        if (! $message || ! $account || $message->folder !== 'Sent' || blank($message->message_id)) {
            return;
        }

        $this->announceWait(MailWaits::expect($account, (string) $message->message_id, (string) $message->to_addresses, $message->subject, $days, $message->date));
    }

    public function endWait(int $id): void
    {
        MailWait::query()->forUser($this->currentUser(), (int) $this->householdId)->whereKey($id)->delete();
        unset($this->waits);

        if ($this->waits->isEmpty()) {
            $this->showWaits = false;
        }
    }

    /**
     * Opens a friendly reminder to the same people, ready to send.
     */
    public function followUp(int $id): void
    {
        $wait = MailWait::query()->forUser($this->currentUser(), (int) $this->householdId)->find($id);

        if (! $wait) {
            return;
        }

        $sent = MailMessage::query()->where('mail_account_id', $wait->mail_account_id)->where('message_id', $wait->message_id)->first();
        $this->resetCompose();
        $this->composeAccountId = $wait->mail_account_id;
        $this->composeTo = implode(', ', $wait->recipients);
        $this->composeSubject = $this->prefixedSubject('Re', (string) $wait->subject);
        $this->composeBody = __("Hello,\n\na short question about my mail of :date: is there any news yet?\n\nKind regards", ['date' => $wait->sent_at->isoFormat('D. MMMM')]).$this->signatureBlock().($sent ? "\n\n".$this->quote($sent) : '');
        $this->composeReplyToId = $sent?->id;
        $this->composeWait = (string) MailWaits::DAYS[0];
        $this->composeWaitId = $wait->id;
        $this->showWaits = false;
        $this->showCompose = true;
    }

    /**
     * After sending: the follow-up replaces the old wait, and a new one starts if wanted.
     */
    private function waitForSent(?string $messageId): bool
    {
        if ($this->composeWaitId) {
            MailWait::query()->forUser($this->currentUser(), (int) $this->householdId)->whereKey($this->composeWaitId)->delete();
        }

        $account = $this->composeAccount();
        $wait = $account && $messageId && $this->composeWait !== '' ? MailWaits::expect($account, $messageId, $this->composeTo, $this->composeSubject, (int) $this->composeWait) : null;
        unset($this->waits);

        return $wait !== null;
    }

    private function announceWait(?MailWait $wait): void
    {
        unset($this->waits);

        if ($wait) {
            $this->lastMoveId = null;
            $this->markUndo = null;
            $this->flash = __('You will be reminded on :date if nobody has answered.', ['date' => $wait->remind_at->isoFormat('dd, D. MMM')]);
        }
    }
}
