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

namespace pocketmine;

use PHPUnit\Framework\TestCase;
use pocketmine\timings\Timings;

final class MemoryManagerTest extends TestCase{
	public function testLowMemoryReplacesScheduledCollection() : void{
		Timings::init();
		$manager = $this->getMockBuilder(MemoryManager::class)->disableOriginalConstructor()->onlyMethods(["trigger", "triggerGarbageCollector"])->getMock();
		foreach(["memoryLimit" => 0, "globalMemoryLimit" => 1, "checkRate" => 1, "garbageCollectionPeriod" => 1] as $name => $value){
			(new \ReflectionProperty(MemoryManager::class, $name))->setValue($manager, $value);
		}
		$manager->expects(self::once())->method("trigger")->with(self::greaterThan(1), 1, true);
		$manager->expects(self::never())->method("triggerGarbageCollector");
		$manager->check();
	}
}
