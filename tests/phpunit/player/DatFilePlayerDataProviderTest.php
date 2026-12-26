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

namespace pocketmine\player;

use PHPUnit\Framework\TestCase;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\scheduler\AsyncPool;
use pocketmine\snooze\SleeperHandler;
use pocketmine\thread\ThreadSafeClassLoader;
use pocketmine\utils\Filesystem;
use pocketmine\utils\MainLogger;
use Symfony\Component\Filesystem\Path;
use function define;
use function dirname;
use function mkdir;
use function sys_get_temp_dir;
use function uniqid;
use function usleep;

final class DatFilePlayerDataProviderTest extends TestCase{
	private string $path;
	private AsyncPool $pool;

	public function setUp() : void{
		@define('pocketmine\\COMPOSER_AUTOLOADER_PATH', dirname(__DIR__, 3) . '/vendor/autoload.php');
		$this->path = Path::join(sys_get_temp_dir(), "pmmp-player-data-" . uniqid());
		mkdir($this->path);
		$this->pool = new AsyncPool(4, 1024, new ThreadSafeClassLoader(), new MainLogger(null, false, "Main", new \DateTimeZone('UTC')), new SleeperHandler());
	}

	public function tearDown() : void{
		$this->pool->shutdown();
		Filesystem::recursiveUnlink($this->path);
	}

	private function readFromDisk(string $name) : ?int{
		return (new DatFilePlayerDataProvider($this->path))->loadData($name)?->getInt("v");
	}

	public function testNewestDataWins() : void{
		$provider = new DatFilePlayerDataProvider($this->path, $this->pool);
		for($i = 0; $i < 200; ++$i){
			$provider->saveData("Steve", CompoundTag::create()->setInt("v", $i));
			self::assertTrue($provider->hasData("steve"));
			self::assertSame($i, $provider->loadData("STEVE")?->getInt("v"), "Data must be readable before they're written");
		}
		while($this->pool->collectTasks()){
			usleep(1000);
		}
		self::assertSame(199, $this->readFromDisk("steve"));
		self::assertSame(199, $provider->loadData("steve")?->getInt("v"));
	}

	public function testStopAsyncWritesDoesNotNeedWorkers() : void{
		$provider = new DatFilePlayerDataProvider($this->path, $this->pool);
		for($i = 0; $i < 50; ++$i){
			$provider->saveData("123", CompoundTag::create()->setInt("v", $i));
			$provider->saveData("Player$i", CompoundTag::create()->setInt("v", $i));
		}
		$provider->stopAsyncWrites();
		self::assertSame(49, $this->readFromDisk("123"));
		for($i = 0; $i < 50; ++$i){
			self::assertSame($i, $this->readFromDisk("Player$i"));
		}
		$provider->saveData("123", CompoundTag::create()->setInt("v", 1000));
		self::assertSame(1000, $this->readFromDisk("123"));
		$this->pool->shutdown(); //the old tasks must not overwrite anything
		self::assertSame(1000, $this->readFromDisk("123"));
	}

	public function testErrorsAreReported() : void{
		$errors = [];
		$provider = new DatFilePlayerDataProvider($this->path, $this->pool, function(string $name, string $error) use (&$errors) : void{
			$errors[] = $name;
		});
		mkdir(Path::join($this->path, "steve.dat"));
		$provider->saveData("Steve", CompoundTag::create());
		while($this->pool->collectTasks()){
			usleep(1000);
		}
		self::assertSame(["steve"], $errors);
	}
}
