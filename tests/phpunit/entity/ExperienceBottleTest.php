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

namespace pocketmine\entity;

use PHPUnit\Framework\TestCase;
use pocketmine\entity\object\ExperienceOrb;
use pocketmine\entity\projectile\ExperienceBottle;
use pocketmine\event\entity\ProjectileHitEvent;
use pocketmine\math\Vector3;
use pocketmine\world\World;
use function array_sum;
use function max;
use function min;

final class ExperienceBottleTest extends TestCase{

	public function testBottleXpRangeAndOrbSizes() : void{
		$world = self::createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$drops = [];
		$world->method("dropExperience")->willReturnCallback(static function(Vector3 $pos, int $amount) use (&$drops) : array{
			$drops[] = $amount;
			return [];
		});
		$bottle = TestExperienceBottle::create($world);
		$event = self::createStub(ProjectileHitEvent::class);
		for($i = 0; $i < 256; ++$i){
			$bottle->onHit($event);
		}
		self::assertCount(256, $drops);
		self::assertGreaterThanOrEqual(3, min($drops));
		self::assertLessThanOrEqual(10, max($drops));

		foreach([3 => [3], [3, 1], [3, 1, 1], [3, 3], [7], [7, 1], [7, 1, 1], [7, 3]] as $xp => $sizes){
			self::assertSame($sizes, ExperienceOrb::splitIntoOrbSizes($xp));
			self::assertSame($xp, array_sum($sizes));
		}
	}
}

final class TestExperienceBottle extends ExperienceBottle{
	public static function create(World $world) : self{
		$bottle = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
		$bottle->location = new Location(0, 64, 0, $world, 0, 0);
		$bottle->setSilent();
		return $bottle;
	}

	public function __destruct(){}
}
