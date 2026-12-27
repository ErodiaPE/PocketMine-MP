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
use pocketmine\entity\utils\ExperienceUtils;
use pocketmine\utils\Limits;
use function pack;
use function unpack;

final class ExperienceManagerTest extends TestCase{

	private function createExperienceManager() : ExperienceManager{
		return new ExperienceManager(ExperienceTestHuman::create());
	}

	/**
	 * @return array<string, array{int, int, int, int}>
	 */
	public static function xpProgressProvider() : array{
		return [
			"first point" => [1, 0, 1, 7],
			"level 15" => [315, 15, 0, 37],
			"before level 16" => [351, 15, 36, 37],
			"level 16" => [352, 16, 0, 42],
			"first point of level 16" => [353, 16, 1, 42],
			"level 17" => [394, 17, 0, 47],
			"level 30" => [1395, 30, 0, 112],
			"before level 31" => [1506, 30, 111, 112],
			"level 31" => [1507, 31, 0, 121],
			"partway through level 31" => [1567, 31, 60, 121],
			"level 32" => [1628, 32, 0, 130],
			"combined level and save rounding" => [14791208, 1831, 1, 16321],
			"maximum lifetime XP" => [Limits::INT32_MAX, 21863, 75704, 196609],
		];
	}

	/**
	 * @dataProvider xpProgressProvider
	 */
	public function testCurrentTotalXpRoundTrip(int $xp, int $level, int $remainder, int $xpToCompleteLevel) : void{
		$expectedProgress = $remainder / $xpToCompleteLevel;
		self::assertEqualsWithDelta($level + $expectedProgress, ExperienceUtils::getLevelFromXp($xp), 1e-10);

		$manager = $this->createExperienceManager();
		self::assertTrue($manager->setCurrentTotalXp($xp));

		self::assertSame($level, $manager->getXpLevel());
		self::assertEqualsWithDelta($expectedProgress, $manager->getXpProgress(), 1e-10);
		self::assertSame($remainder, $manager->getRemainderXp());
		self::assertSame($xp, $manager->getCurrentTotalXp());

		// XpP is stored in a TAG_Float when the player is saved.
		$saved = unpack("gprogress", pack("g", $manager->getXpProgress()));
		self::assertIsArray($saved);
		$manager->setXpAndProgressNoEvent($level, $saved["progress"]);
		self::assertSame($xp, $manager->getCurrentTotalXp());
	}

	public function testSuccessiveXpGainsPreserveTotal() : void{
		$manager = $this->createExperienceManager();
		$startingXp = 1506;
		self::assertTrue($manager->setCurrentTotalXp($startingXp));

		$gainedXp = 0;
		foreach([1, 1, 1, 3, 11, 4, 97, 1, 7, 11, 127] as $amount){
			self::assertTrue($manager->addXp($amount, false));
			$gainedXp += $amount;
			self::assertSame($startingXp + $gainedXp, $manager->getCurrentTotalXp());
			self::assertSame($gainedXp, $manager->getLifetimeTotalXp());
		}
	}

	public function testFractionalPointsAreTruncatedWhenSettingProgress() : void{
		$manager = $this->createExperienceManager();
		self::assertTrue($manager->setXpProgress(0.5));

		self::assertSame(3, $manager->getRemainderXp());
		self::assertSame(3, $manager->getCurrentTotalXp());
	}

	public function testLevelCostPreservesFractionalProgress() : void{
		$manager = $this->createExperienceManager();
		$manager->setXpAndProgressNoEvent(662, 1289 / 5800);
		self::assertTrue($manager->setXpLevel(661));
		self::assertSame(1286, $manager->getRemainderXp());
	}
}

final class ExperienceTestHuman extends Human{
	public static function create() : self{
		$human = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
		$human->attributeMap = new AttributeMap();
		return $human;
	}

	public function __destruct(){}
}
