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

namespace pocketmine\data\bedrock;

use PHPUnit\Framework\TestCase;
use pocketmine\item\PotionType;
use pocketmine\item\SuspiciousStewType;
use function range;

final class VariantTypeIdMapTest extends TestCase{

	public function testPotionIdsAreContiguousAndRoundTrip() : void{
		$ids = [];
		foreach(PotionType::cases() as $type){
			$ids[] = $id = PotionTypeIdMap::getInstance()->toId($type);
			self::assertSame($type, PotionTypeIdMap::getInstance()->fromId($id));
			$type->getDisplayName();
			$type->getEffects();
		}
		self::assertEqualsCanonicalizing(range(0, 48), $ids);
	}

	public function testSuspiciousStewIdsAreContiguousAndRoundTrip() : void{
		$ids = [];
		foreach(SuspiciousStewType::cases() as $type){
			$ids[] = $id = SuspiciousStewTypeIdMap::getInstance()->toId($type);
			self::assertSame($type, SuspiciousStewTypeIdMap::getInstance()->fromId($id));
			self::assertNotEmpty($type->getEffects());
		}
		self::assertEqualsCanonicalizing(range(0, 12), $ids);
	}
}
