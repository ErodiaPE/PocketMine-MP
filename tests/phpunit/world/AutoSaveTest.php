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

namespace pocketmine\world;

use PHPUnit\Framework\TestCase;
use pocketmine\Server;

final class AutoSaveTest extends TestCase{

	public function testCustomWorldAutosaveCallsPluginSave() : void{
		$world = $this->getMockBuilder(World::class)->disableOriginalConstructor()->onlyMethods(["save"])->getMock();
		$world->expects(self::once())->method("save")->with(false)->willReturn(true);
		$world->autoSave();
	}

	public function testWorldsAreSavedOnDifferentTicks() : void{
		$manager = (new \ReflectionClass(WorldManager::class))->newInstanceWithoutConstructor();
		(new \ReflectionProperty(WorldManager::class, "server"))->setValue($manager, (new \ReflectionClass(Server::class))->newInstanceWithoutConstructor());
		/** @var \ArrayObject<int, int> $saved */
		$saved = new \ArrayObject();
		$worlds = [];
		foreach([1, 2, 3] as $id){
			$world = $this->createMock(World::class);
			$world->method("getPlayers")->willReturn([]);
			$world->method("getLogger")->willReturn(new \SimpleLogger());
			$world->method("autoSave")->willReturnCallback(static function() use ($saved, $id) : void{
				$saved[] = $id;
			});
			$worlds[$id] = $world;
		}
		$loaded = new \ReflectionProperty(WorldManager::class, "worlds");
		$loaded->setValue($manager, $worlds);
		$manager->setAutoSaveInterval(10);
		$log = [];
		for($tick = 1; $tick <= 12; ++$tick){
			if($tick === 11){
				unset($worlds[2]); //unloaded while waiting
				$loaded->setValue($manager, $worlds);
			}
			$manager->tick($tick);
			$log[$tick] = $saved->getArrayCopy();
		}
		self::assertSame([], $log[9]);
		self::assertSame([1], $log[10]);
		self::assertSame([1, 3], $log[11]);
		self::assertSame([1, 3], $log[12]);
	}
}
