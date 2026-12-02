<?php

/*
 * This file is part of silexlabs/flarum-mailing-list.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SilexLabs\MailingList\Subscription;

use Flarum\Discussion\Event\Started;
use Flarum\Tags\Event\DiscussionWasTagged;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Queue;

/**
 * Pushes the work on the queue: nothing runs in the author's request.
 * Same triggers as fof/follow-tags' QueueNotificationJobs, so a discussion
 * held for approval is handled when its first post is approved.
 */
class QueueSubscribeTagLurkers
{
    public function __construct(
        protected Queue $queue
    ) {
    }

    public function subscribe(Dispatcher $events): void
    {
        $events->listen(Started::class, [$this, 'whenStarted']);
        $events->listen(DiscussionWasTagged::class, [$this, 'whenRetagged']);

        if (class_exists('Flarum\Approval\Event\PostWasApproved')) {
            $events->listen('Flarum\Approval\Event\PostWasApproved', [$this, 'whenApproved']);
        }
    }

    public function whenStarted(Started $event): void
    {
        $this->queue->push(new SubscribeTagLurkers($event->discussion, SubscribeTagLurkers::ON_START));
    }

    public function whenRetagged(DiscussionWasTagged $event): void
    {
        $this->queue->push(new SubscribeTagLurkers($event->discussion, SubscribeTagLurkers::ON_RETAG));
    }

    public function whenApproved(object $event): void
    {
        $post = $event->post ?? null;

        if (! $post || (int) $post->number !== 1 || ! $post->discussion) {
            return;
        }

        $this->queue->push(new SubscribeTagLurkers($post->discussion, SubscribeTagLurkers::ON_START));
    }
}
