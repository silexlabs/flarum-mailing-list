<?php

/*
 * This file is part of silexlabs/flarum-mailing-list.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SilexLabs\MailingList\Queue;

use Flarum\Foundation\AbstractServiceProvider;
use Flarum\Foundation\Config;
use Illuminate\Container\Container as ContainerImplementation;
use Illuminate\Queue\DatabaseQueue;

/**
 * Rebinds `flarum.queue.connection` to the same DatabaseQueue that core builds
 * when config.php contains `'queue' => ['driver' => 'database']`
 * (Flarum\Queue\QueueServiceProvider::register, flarum/core v2.0.2).
 *
 * Everything else (RoutingQueue wrapper, failed jobs table, queue:* commands,
 * the every-minute `queue:work --stop-when-empty` scheduled task, admin stats
 * widget) is resolved lazily from that binding by core, so it follows.
 *
 * If config.php already sets a queue driver, this provider does nothing.
 */
class DatabaseQueueServiceProvider extends AbstractServiceProvider
{
    public function register(): void
    {
        /** @var Config $config */
        $config = $this->container->make(Config::class);

        if ($config->queueDriver() !== null) {
            return;
        }

        $this->container->singleton('flarum.queue.connection', function (ContainerImplementation $container) {
            $queue = new DatabaseQueue(
                $container->make('db.connection'),
                'queue_jobs',
                'default',
                60
            );

            $queue->setContainer($container);
            $queue->setConnectionName('flarum');

            return $queue;
        });
    }
}
