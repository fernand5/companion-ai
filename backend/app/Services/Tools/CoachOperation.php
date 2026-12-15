<?php

namespace App\Services\Tools;

use App\Models\Conversation;
use App\Models\User;

/**
 * Which user message the coach is acting on right now, so that a logging tool can give what it saves an identity that
 * survives a repeated call, a model retry and a resent message.
 *
 * The identity is the user, the conversation, the message and what was done. The message is named by the id the client
 * sent with it (kept across retries of the same send, even when the failed turn was removed), else by its row id.
 * A later message, another conversation or another user is a new operation. Two sessions in one message that differ in
 * their numbers are two; identical ones are one unless the call says it is a further occurrence.
 */
final class CoachOperation
{
    private ?int $userId = null;

    private ?string $message = null;

    public function begin(User $user, Conversation $conversation, string $messageKey): void
    {
        $this->userId = $user->id;
        $this->message = "{$user->id}|{$conversation->id}|{$messageKey}";
    }

    public function end(): void
    {
        $this->userId = null;
        $this->message = null;
    }

    /**
     * The request id for one thing to be saved, or null outside a chat turn (nothing to bind it to).
     *
     * @param  array<int|string, mixed>  $content  what identifies the session: date, exercises, numbers
     */
    public function requestId(User $user, string $tool, array $content, int $occurrence = 1): ?string
    {
        if ($this->message === null || $this->userId !== $user->id) {
            return null;
        }

        $hash = sha1(implode('|', ['coach', $this->message, $tool, json_encode($content), max(1, $occurrence)]));
        $variant = dechex((hexdec($hash[16]) & 0x3) | 0x8);

        return sprintf('%s-%s-5%s-%s%s-%s', substr($hash, 0, 8), substr($hash, 8, 4), substr($hash, 13, 3), $variant, substr($hash, 17, 3), substr($hash, 20, 12));
    }
}
