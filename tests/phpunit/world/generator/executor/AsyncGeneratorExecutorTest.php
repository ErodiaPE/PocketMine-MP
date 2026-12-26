<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author PocketMine Team
 * @link http://www.pocketmine.net/
 *
 *
 */

declare(strict_types=1);

namespace pocketmine\world\generator\executor;

use PHPUnit\Framework\TestCase;
use pocketmine\scheduler\AsyncPool;
use pocketmine\scheduler\AsyncPoolWorkerEntry;
use pocketmine\snooze\SleeperHandler;
use pocketmine\thread\ThreadSafeClassLoader;
use pocketmine\utils\MainLogger;
use pocketmine\world\generator\Flat;
use pocketmine\world\World;
use function define;
use function defined;
use function dirname;
use function microtime;
use function usleep;

final class AsyncGeneratorExecutorTest extends TestCase{

	/**
	 * A stopped worker loses its generator context. It must be registered again even if other workers still run.
	 */
	public function testGeneratorIsRegisteredAgainAfterWorkerRestart() : void{
		if(!defined('pocketmine\\COMPOSER_AUTOLOADER_PATH')){
			define('pocketmine\\COMPOSER_AUTOLOADER_PATH', dirname(__DIR__, 5) . '/vendor/autoload.php');
		}
		$logger = new MainLogger(null, false, "Main", new \DateTimeZone('UTC'));
		$pool = new AsyncPool(2, 1024, new ThreadSafeClassLoader(), $logger, new SleeperHandler());
		try{
			$setup = new GeneratorExecutorSetupParameters(World::Y_MIN, World::Y_MAX, 0, Flat::class, "2;bedrock,2xdirt,grass;1;");
			$executor = new AsyncGeneratorExecutor($logger, $pool, $setup);

			$adjacentChunks = [];
			for($x = -1; $x <= 1; ++$x){
				for($z = -1; $z <= 1; ++$z){
					if($x !== 0 || $z !== 0){
						$adjacentChunks[World::chunkHash($x, $z)] = null;
					}
				}
			}
			$populated = 0;
			$populate = function() use ($executor, $adjacentChunks, &$populated) : void{
				$executor->populate(0, 0, null, $adjacentChunks, function() use (&$populated) : void{
					++$populated;
				});
			};
			$drain = function() use ($pool) : void{
				$timeout = microtime(true) + 30;
				while($pool->collectTasks()){
					self::assertLessThan($timeout, microtime(true), "Timed out waiting for workers");
					usleep(1000);
				}
			};

			//the second request starts worker 1, because worker 0 still has uncollected tasks
			$populate();
			$populate();
			$drain();
			self::assertSame([0, 1], $pool->getRunningWorkers());

			//only worker 0 has been idle for long enough to be stopped
			$workers = (new \ReflectionProperty($pool, "workers"))->getValue($pool);
			self::assertIsArray($workers);
			$worker = $workers[0] ?? null;
			self::assertInstanceOf(AsyncPoolWorkerEntry::class, $worker);
			$worker->lastUsed = 0;
			unset($workers, $worker);
			self::assertSame(1, $pool->shutdownUnusedWorkers());
			self::assertSame([1], $pool->getRunningWorkers());

			//worker 1 is chosen first, then worker 0 is started again
			$populate();
			$populate();
			$drain();
			self::assertSame(4, $populated);
		}finally{
			$pool->shutdown();
		}
	}
}
