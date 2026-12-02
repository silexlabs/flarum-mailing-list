<?php

/*
 * This file is part of silexlabs/flarum-mailing-list.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SilexLabs\MailingList\Mail;

use Flarum\Mail\Event\EmailSendFailed;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Mail\Events\MessageSent;

/**
 * One email per post and per person. A single post can trigger several
 * notification types for the same person (subscriptions `newPost`,
 * follow-tags `newPostInTag` / `newDiscussionInTag`, mentions), each its own
 * job and its own email: core only deduplicates identical notifications
 * (SendEmailNotificationJob::lockKey includes the type).
 *
 * The first email claims a lock that is never released, so it expires after
 * TTL. If sending fails (core Mailer dispatches EmailSendFailed before
 * rethrowing), the claim is dropped so the retried job, or another
 * notification type, can still deliver the post.
 */
class DuplicateGuard
{
    public const TTL = 7 * 24 * 3600;

    /**
     * Claim of the email being sent in this process. Mails are sent one after
     * the other by a worker, so one slot is enough.
     */
    private static ?Lock $pending = null;

    public function __construct(
        protected CacheRepository $cache
    ) {
    }

    /**
     * True when this person has not been emailed this post yet.
     */
    public function claim(int $postId, int $userId): bool
    {
        $store = $this->cache->getStore();

        if (! $store instanceof LockProvider) {
            return true;
        }

        $lock = $store->lock(sprintf('silexlabs-mailing-list.mailed:%d:%d', $postId, $userId), self::TTL);

        if (! $lock->get()) {
            return false;
        }

        self::$pending = $lock;

        return true;
    }

    public function whenSent(MessageSent $event): void
    {
        self::$pending = null;
    }

    public function whenFailed(EmailSendFailed $event): void
    {
        if (self::$pending) {
            self::$pending->forceRelease();
            self::$pending = null;
        }
    }
}
