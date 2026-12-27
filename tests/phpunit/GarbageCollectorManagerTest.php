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

final class GarbageCollectorManagerTest extends TestCase{

	public function testThresholdFollowsAmountOfGarbage() : void{
		$manager = new GarbageCollectorManager(new \PrefixedLogger(self::createStub(\Logger::class), "test"), null);
		$adjust = new \ReflectionMethod($manager, "adjustGcThreshold");
		$default = $manager->getThreshold();

		$adjust->invoke($manager, 0, 0);
		self::assertSame($default * 2, $manager->getThreshold());
		$adjust->invoke($manager, 1, 0);
		self::assertSame($default * 2 + 10_000, $manager->getThreshold(), "Some garbage was found, so don't back off too fast");

		for($i = 0; $i < 10; ++$i){
			$adjust->invoke($manager, 0, 0);
		}
		self::assertGreaterThanOrEqual(320_000, $manager->getThreshold());
		self::assertLessThan(500_000, $manager->getThreshold(), "Growth must slow down when the threshold is large");

		for($i = 0; $i < 10; ++$i){
			$adjust->invoke($manager, 1000, 0);
		}
		self::assertSame($default, $manager->getThreshold());
	}
}
