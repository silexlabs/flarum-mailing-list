<?php

/*
 * This file is part of silexlabs/flarum-mailing-list.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Flarum\Extend;
use Flarum\Extension\ExtensionManager;
use Flarum\Mail\Event\EmailSendFailed;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use SilexLabs\MailingList\Mail\DuplicateGuard;
use SilexLabs\MailingList\Mail\ThreadNotificationEmail;
use SilexLabs\MailingList\Queue\DatabaseQueueServiceProvider;
use SilexLabs\MailingList\Subscription\QueueSubscribeTagLurkers;
use SilexLabs\MailingList\Subscription\SendEveryPostToTagLurkers;

return [
    // 1. Background queue: mails leave the author's request.
    (new Extend\ServiceProvider())->register(DatabaseQueueServiceProvider::class),

    // 2. Threaded conversations. Extension listeners are registered in a
    // `booted` callback (Extend\Event), after core's MailServiceProvider::boot
    // registered MutateEmail (replaced by ramon/mail-reply's
    // CombinedEmailMutator): this listener sees the Reply-To and the ` #id`
    // subject suffix already set, and runs last.
    (new Extend\Event())
        ->listen(MessageSending::class, ThreadNotificationEmail::class)
        ->listen(MessageSent::class, [DuplicateGuard::class, 'whenSent'])
        ->listen(EmailSendFailed::class, [DuplicateGuard::class, 'whenFailed']),

    (new Extend\Settings())
        ->default('silexlabs-mailing-list.subject_prefix', ''),

    // 3. Every reply of a lurked tag by email.
    (new Extend\Conditional())
        ->when(
            fn (ExtensionManager $extensions) => $extensions->isEnabled('flarum-subscriptions')
                && $extensions->isEnabled('flarum-tags')
                && $extensions->isEnabled('fof-follow-tags'),
            fn () => [
                (new Extend\Event())
                    ->subscribe(QueueSubscribeTagLurkers::class),

                (new Extend\Notification())
                    ->beforeSending(SendEveryPostToTagLurkers::class),
            ]
        ),
];
