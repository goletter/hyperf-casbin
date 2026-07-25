<?php

declare(strict_types=1);

namespace Goletter\Casbin;

use Casbin\Enforcer as BaseEnforcer;
use Casbin\Bridge\Logger\LoggerBridge;
use Casbin\Log\Log;
use Casbin\Model\Model;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Logger\LoggerFactory;
use InvalidArgumentException;
use Psr\Container\ContainerInterface;
use function Hyperf\Support\make;

class EnforcerFactory
{

    public function __invoke(ContainerInterface $container): BaseEnforcer
    {
        $config = $container->get(ConfigInterface::class)->get('casbin');
        if (!is_array($config)) {
            throw new InvalidArgumentException('Enforcer config is not defined.');
        }

        if ($config['log']['enabled'] ?? false) {
            $logger = $container->get(LoggerFactory::class)->get();
            Log::setLogger(new LoggerBridge($logger));
        }

        $model = new Model();
        $configType = $config['model']['config_type'] ?? null;
        if ($configType === 'file') {
            $model->loadModel($config['model']['config_file_path'] ?? '');
        } elseif ($configType === 'text') {
            $model->loadModelFromText($config['model']['config_text'] ?? '');
        } else {
            throw new InvalidArgumentException('Enforcer model config_type must be "file" or "text".');
        }

        if (empty($config['adapter']['class'])) {
            throw new InvalidArgumentException('Enforcer adapter is not defined.');
        }

        $adapter = make($config['adapter']['class'], $config['adapter']['constructor'] ?? []);
        $enforcer = new BaseEnforcer($model, $adapter, $config['log']['enabled'] ?? false);

        //set watcher
        if (($config['watcher']['enabled'] ?? false) && !empty($config['watcher']['class'])) {
            $watcher = make($config['watcher']['class'], $config['watcher']['constructor'] ?? []);
            $enforcer->setWatcher($watcher);
        }

        return $enforcer;
    }
}
