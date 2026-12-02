<?php

/*
 * This file is part of silexlabs/flarum-mailing-list.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SilexLabs\MailingList\Subscription;

use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * People who follow a tag with fof/follow-tags, at level `follow` or `lurk`.
 * In a mailing list, following a list means receiving every message, so both
 * levels get every reply here (follow-tags itself only promises new
 * discussions for `follow`; this extension widens that on purpose).
 *
 * Same exclusion as follow-tags' own jobs (NotificationJob::recipientsAmong):
 * whoever ignores one of the discussion's tags is not a recipient.
 */
class TagLurkers
{
    /**
     * @param int[] $tagIds
     * @return Builder<User>
     */
    public function among(array $tagIds): Builder
    {
        return User::query()
            ->select('users.*')
            ->whereExists(function (QueryBuilder $lurking) use ($tagIds) {
                $lurking->selectRaw('1')
                    ->from('tag_user as lurking')
                    ->whereColumn('lurking.user_id', 'users.id')
                    ->whereIn('lurking.tag_id', $tagIds)
                    ->whereIn('lurking.subscription', ['follow', 'lurk']);
            })
            ->whereNotExists(function (QueryBuilder $ignored) use ($tagIds) {
                $ignored->selectRaw('1')
                    ->from('tag_user as ignored')
                    ->whereColumn('ignored.user_id', 'users.id')
                    ->whereIn('ignored.tag_id', $tagIds)
                    ->where('ignored.subscription', 'ignore');
            })
            ->with('groups');
    }

    /**
     * A lurker who switched off follow-tags' reply notifications (both alert
     * and email for `newPostInTag`) said they do not want replies: respected.
     */
    public static function wantsReplies(User $user): bool
    {
        return $user->shouldEmail('newPostInTag') || $user->shouldAlert('newPostInTag');
    }
}
