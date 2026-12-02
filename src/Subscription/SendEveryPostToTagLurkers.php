<?php

/*
 * This file is part of silexlabs/flarum-mailing-list.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SilexLabs\MailingList\Subscription;

use Flarum\Foundation\ErrorHandling\LogReporter;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Subscriptions\Notification\NewPostBlueprint;
use Flarum\User\User;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Throwable;

/**
 * flarum/subscriptions only sends a follower the reply that comes right after
 * the last post they read, unless their `notify_for_all_posts` preference is on
 * (Job\SendReplyNotification). Someone who only reads by email never moves
 * `last_read_post_number`, so after one reply they get nothing more.
 *
 * Instead of switching that preference on for people, this adds to the
 * recipients of each `newPost` notification the followers of the discussion
 * who lurk one of its tags: lurking is their own request to be notified of
 * "all new discussions and replies". Nobody else's notifications change.
 *
 * Runs inside NotificationSyncer::sync, so inside subscriptions' queued job,
 * never in the author's request.
 */
class SendEveryPostToTagLurkers
{
    public function __construct(
        protected TagLurkers $lurkers,
        protected LogReporter $log
    ) {
    }

    /**
     * @param User[] $recipients
     * @return User[]
     */
    public function __invoke(BlueprintInterface $blueprint, array $recipients): array
    {
        if (! $blueprint instanceof NewPostBlueprint) {
            return $recipients;
        }

        try {
            $post = $blueprint->post;
            $discussion = $post->discussion;

            if (! $discussion) {
                return $recipients;
            }

            $tagIds = $discussion->tags()->pluck('tags.id')->all();

            if (empty($tagIds)) {
                return $recipients;
            }

            $already = array_map(fn (User $user) => (int) $user->id, $recipients);

            $missing = $this->lurkers->among($tagIds)
                ->where('users.id', '!=', $post->user_id)
                ->whereNotIn('users.id', $already)
                ->whereExists(function (QueryBuilder $state) use ($discussion) {
                    $state->selectRaw('1')
                        ->from('discussion_user as followed')
                        ->whereColumn('followed.user_id', 'users.id')
                        ->where('followed.discussion_id', $discussion->id)
                        ->where('followed.subscription', 'follow');
                })
                ->get();

            foreach ($missing as $user) {
                if (TagLurkers::wantsReplies($user) && $post->isVisibleTo($user)) {
                    $recipients[] = $user;
                }
            }
        } catch (Throwable $e) {
            $this->log->report($e);
        }

        return $recipients;
    }
}
