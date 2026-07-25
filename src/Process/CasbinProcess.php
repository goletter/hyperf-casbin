<?php

declare(strict_types=1);

namespace Goletter\Casbin\Process;

use Goletter\Casbin\Event\PipeMessage;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Process\AbstractProcess;
use Hyperf\Redis\Redis;
use Psr\Container\ContainerInterface;
use Redis as RedisExtension;
use Swoole\Server;

class CasbinProcess extends AbstractProcess
{

    protected Server $server;

    protected ConfigInterface $config;

    public function __construct(protected ContainerInterface $container)
    {
        $this->name = 'casbin-watcher';
        $this->config = $container->get(ConfigInterface::class);
        parent::__construct($container);
    }

    public function handle(): void
    {
        $redis = $this->container->get(Redis::class);
        $redis->setOption(RedisExtension::OPT_READ_TIMEOUT, -1);
        $channel = $this->config->get('casbin.watcher.constructor.channel') ?? 'casbin';
        $redis->subscribe([$channel], function () {
            $server = $this->server;
            $workerCount = $server->setting['worker_num'] + ($server->setting['task_worker_num'] ?? 0) - 1;
            for ($workerId = 0; $workerId <= $workerCount; ++$workerId) {
                $server->sendMessage(new PipeMessage(PipeMessage::LOAD_POLICY), $workerId);
            }
        });
    }

    public function bind($server): void
    {
        $this->server = $server;
        parent::bind($server);
    }

    public function isEnable($server): bool
    {
        return $this->config->get('casbin.watcher.enabled') === true;
    }
}
