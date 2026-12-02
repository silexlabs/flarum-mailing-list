<?php

/*
 * This file is part of silexlabs/flarum-mailing-list.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SilexLabs\MailingList\Mail;

use Flarum\Discussion\Discussion;
use Flarum\Foundation\Config;
use Flarum\Foundation\ErrorHandling\LogReporter;
use Flarum\Post\Post;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Mail\Events\MessageSending;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * Makes every notification about a post look like a mailing list message, so
 * that Gmail, Thunderbird, Apple Mail and Outlook group a discussion into one
 * conversation:
 *
 * - `Message-ID: <post.{id}@{forum host}>`, the same for every recipient of a
 *   post, like a list does;
 * - `In-Reply-To` the post it answers (flarum/mentions), else the first post;
 *   `References` the first post, then that parent;
 * - one subject per discussion: `{prefix} {title}`, `Re: ` for replies,
 *   whatever the notification type and the recipient's language. This also
 *   drops the ` #{postId}` suffix ramon/mail-reply appends (its Reply-To,
 *   which carries the post, is left untouched);
 * - at most one email per post and per person (DuplicateGuard).
 *
 * Runs after ramon/mail-reply's CombinedEmailMutator: see extend.php.
 * Returns null so `until()` goes on, or false to cancel a duplicate.
 */
class ThreadNotificationEmail
{
    /**
     * Notification types whose email is the content of one post. Other types
     * (password, suspension, private discussion invitations...) are left alone.
     */
    public const POST_TYPES = [
        'newPost',            // flarum/subscriptions
        'postMentioned',      // flarum/mentions
        'userMentioned',      // flarum/mentions
        'groupMentioned',     // flarum/mentions
        'newPostInTag',       // fof/follow-tags
        'newDiscussionInTag', // fof/follow-tags
        'newDiscussionTag',   // fof/follow-tags, discussion moved to a tag
    ];

    public function __construct(
        protected SettingsRepositoryInterface $settings,
        protected Config $config,
        protected DuplicateGuard $guard,
        protected LogReporter $log
    ) {
    }

    public function handle(MessageSending $event): ?bool
    {
        try {
            $user = $event->data['user'] ?? null;
            $blueprint = $event->data['blueprint'] ?? null;
            $message = $event->message;

            if (! $user instanceof User || ! is_object($blueprint) || ! $message instanceof Email) {
                return null;
            }

            if (! method_exists($blueprint, 'getType') || ! in_array($blueprint::getType(), self::POST_TYPES, true)) {
                return null;
            }

            $post = $this->contentPost($blueprint);
            $discussion = $post?->discussion;

            if (! $post || ! $discussion) {
                return null;
            }

            if (! $this->guard->claim((int) $post->id, (int) $user->id)) {
                return false;
            }

            $this->thread($message, $post, $discussion, $this->parentPost($blueprint, $post, $discussion));
        } catch (Throwable $e) {
            $this->log->report($e);
        }

        return null;
    }

    /**
     * The post whose content the email carries. For a "replied to your post"
     * mention that is `reply`, not `post` (the one being answered).
     */
    protected function contentPost(object $blueprint): ?Post
    {
        foreach (['reply', 'post'] as $property) {
            if (property_exists($blueprint, $property) && $blueprint->$property instanceof Post) {
                return $blueprint->$property;
            }
        }

        $subject = method_exists($blueprint, 'getSubject') ? $blueprint->getSubject() : null;

        return $subject instanceof Post ? $subject : null;
    }

    /**
     * The earlier post of the same discussion this one answers, when known.
     */
    protected function parentPost(object $blueprint, Post $post, Discussion $discussion): ?Post
    {
        // "replied to your post": `post` is the one answered.
        if (property_exists($blueprint, 'reply') && property_exists($blueprint, 'post')
            && $blueprint->post instanceof Post && $blueprint->post->id !== $post->id
            && (int) $blueprint->post->discussion_id === (int) $discussion->id) {
            return $blueprint->post;
        }

        // Replies posted by ramon/mail-reply start with `@"name"#p{id}`, a
        // post mention: flarum/mentions stores it in post_mentions_post.
        try {
            return $post->mentionsPosts()
                ->where('posts.discussion_id', $discussion->id)
                ->where('posts.number', '<', $post->number)
                ->orderBy('posts.number', 'desc')
                ->first();
        } catch (Throwable) {
            // flarum/mentions disabled: no such relation.
            return null;
        }
    }

    protected function thread(Email $message, Post $post, Discussion $discussion, ?Post $parent): void
    {
        $headers = $message->getHeaders();
        $isFirstPost = (int) $post->id === (int) $discussion->first_post_id || (int) $post->number === 1;

        $headers->remove('Message-ID');
        $headers->addIdHeader('Message-ID', $this->messageId((int) $post->id));

        $headers->remove('In-Reply-To');
        $headers->remove('References');

        if (! $isFirstPost && $discussion->first_post_id) {
            $root = $this->messageId((int) $discussion->first_post_id);
            $references = [$root];

            if ($parent && (int) $parent->id !== (int) $discussion->first_post_id) {
                $references[] = $this->messageId((int) $parent->id);
            }

            $headers->addIdHeader('In-Reply-To', end($references));
            $headers->addIdHeader('References', $references);
        }

        $message->subject($this->subject($discussion, $isFirstPost));
    }

    protected function subject(Discussion $discussion, bool $isFirstPost): string
    {
        $prefix = trim((string) $this->settings->get('silexlabs-mailing-list.subject_prefix', ''));
        $title = trim((string) preg_replace('/\s+/u', ' ', (string) $discussion->title));
        $subject = $prefix === '' ? $title : $prefix.' '.$title;

        return $isFirstPost ? $subject : 'Re: '.$subject;
    }

    /**
     * Stable and valid as an addr-spec (Symfony's IdentificationHeader checks
     * it). No angle brackets: Symfony adds them.
     */
    protected function messageId(int $postId): string
    {
        $host = strtolower((string) $this->config->url()->getHost());

        if ($host === '' || ! preg_match('/^[a-z0-9.-]+$/', $host)) {
            $host = 'flarum.invalid';
        }

        return sprintf('post.%d@%s', $postId, $host);
    }
}
