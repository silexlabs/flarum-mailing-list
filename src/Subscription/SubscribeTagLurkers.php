<?php

/*
 * This file is part of silexlabs/flarum-mailing-list.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SilexLabs\MailingList\Subscription;

use Flarum\Discussion\Discussion;
use Flarum\Queue\AbstractJob;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Follows the discussion (flarum/subscriptions, `discussion_user.subscription
 * = 'follow'`) on behalf of everyone who lurks one of its tags, so that the
 * discussion's replies reach them like the messages of a mailing list.
 *
 * Never touches anybody who already chose for this discussion:
 * - on start, a row with a subscription (`follow` or `ignore`) is kept as is;
 *   a row without one (the person opened the discussion before this job ran)
 *   is filled in;
 * - on retag, any existing row is kept as is, because an empty subscription
 *   may be someone who clicked "Not following".
 *
 * The author is left out: following their own discussion is their
 * `followAfterCreate` preference (flarum/subscriptions FollowAfterCreate).
 */
class SubscribeTagLurkers extends AbstractJob
{
    public const ON_START = 'start';

    public const ON_RETAG = 'retag';

    public function __construct(
        protected Discussion $discussion,
        protected string $mode = self::ON_START
    ) {
        parent::__construct();
    }

    public function handle(TagLurkers $lurkers): void
    {
        $discussion = $this->discussion;

        if (! $discussion->exists || $discussion->hidden_at !== null) {
            return;
        }

        $tagIds = $discussion->tags()->pluck('tags.id')->all();
        $firstPost = $discussion->firstPost ?? $discussion->posts()->orderBy('number')->first();

        if (empty($tagIds) || ! $firstPost) {
            return;
        }

        $retag = $this->mode === self::ON_RETAG;

        $lurkers->among($tagIds)
            ->where('users.id', '!=', $discussion->user_id)
            ->whereNotExists(function (QueryBuilder $state) use ($discussion, $retag) {
                $state->selectRaw('1')
                    ->from('discussion_user as chosen')
                    ->whereColumn('chosen.user_id', 'users.id')
                    ->where('chosen.discussion_id', $discussion->id);

                if (! $retag) {
                    $state->whereNotNull('chosen.subscription');
                }
            })
            ->chunkById(100, function (Collection $users) use ($discussion, $firstPost) {
                /** @var User $user */
                foreach ($users as $user) {
                    if (! TagLurkers::wantsReplies($user)) {
                        continue;
                    }

                    if (! $discussion->newQuery()->whereVisibleTo($user)->find($discussion->id)
                        || ! $firstPost->isVisibleTo($user)) {
                        continue;
                    }

                    $state = $discussion->stateFor($user);

                    // Re-read: the person may have chosen since the query ran.
                    if ($state->subscription !== null) {
                        continue;
                    }

                    $state->subscription = 'follow';
                    $state->save();
                }
            }, 'users.id', 'id');
    }
}
