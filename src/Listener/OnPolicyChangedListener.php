<?php

declare(strict_types=1);

namespace Goletter\Casbin\Listener;

use Goletter\Casbin\Event\PolicyChanged;
use Goletter\Casbin\Event\PipeMessage;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Event\Contract\ListenerInterface;
use Hyperf\Process\ProcessCollector;
use Hyperf\Server\CoroutineServer;
use Hyperf\Server\ServerManager;
use InvalidArgumentException;
use Psr\Container\ContainerInterface;
use Swoole\Server;

class OnPolicyChangedListener implements ListenerInterface
{

    private ContainerInterface $container;

    private ConfigInterface $config;

    public function __construct(ContainerInterface $container, ConfigInterface $config)
    {
        $this->container = $container;
        $this->config = $config;
    }

    public function listen(): array
    {
        return [
            PolicyChanged::class,
        ];
    }

    public function process(object $event): void
    {
        if ($this->config->get('casbin.watcher.enabled') === true) { // 启用 watcher 时由 Redis 进程同步策略。
            return;
        }
        if (count(ServerManager::list()) > 0 && $event instanceof PolicyChanged) {
            $serverConfig = $this->container->get(ConfigInterface::class)->get('server', []);
            if (!$serverConfig) {
                throw new InvalidArgumentException('At least one server should be defined.');
            }
            if (!isset($serverConfig['type']) || $serverConfig['type'] !== CoroutineServer::class) {
                $server = $this->container->get(Server::class);
                $workerCount = $server->setting['worker_num'] + ($server->setting['task_worker_num'] ?? 0) - 1;
                if ($workerCount > 0) {
                    for ($workerId = 0; $workerId <= $workerCount; ++$workerId) {
                        if ($server->worker_id > -1 && $server->worker_id !== $workerId) {
                            $server->sendMessage(new PipeMessage(PipeMessage::LOAD_POLICY), $workerId);
                        }
                    }
                }
            }
            if (class_exists(ProcessCollector::class) && !ProcessCollector::isEmpty()) {
                $processes = ProcessCollector::all();
                if ($processes) {
                    $string = serialize(new PipeMessage(PipeMessage::LOAD_POLICY));
                    foreach ($processes as $process) {
                        $process->exportSocket()->send($string, 10);
                    }
                }
            }
        }
    }
}
