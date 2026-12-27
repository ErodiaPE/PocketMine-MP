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

namespace pocketmine\block;

use PHPUnit\Framework\TestCase;
use pocketmine\block\utils\WallConnectionType;
use pocketmine\math\Facing;

class FloraTest extends TestCase{

	public function testPaleMossCarpetStateIdCoversConnections() : void{
		$plain = VanillaBlocks::PALE_MOSS_CARPET();
		$climbing = VanillaBlocks::PALE_MOSS_CARPET()->setConnection(Facing::EAST, WallConnectionType::TALL);
		$upper = VanillaBlocks::PALE_MOSS_CARPET()->setTop(true)->setConnection(Facing::EAST, WallConnectionType::SHORT);

		self::assertNotSame($plain->getStateId(), $climbing->getStateId());
		self::assertNotSame($climbing->getStateId(), $upper->getStateId());
		self::assertEmpty($upper->getCollisionBoxes());
	}

	public function testSegmentCountIsBounded() : void{
		$this->expectException(\InvalidArgumentException::class);
		VanillaBlocks::LEAF_LITTER()->setCount(LeafLitter::MAX_COUNT + 1);
	}

	public function testEyeblossomVariants() : void{
		self::assertTrue(VanillaBlocks::OPEN_EYEBLOSSOM()->isOpen());
		self::assertFalse(VanillaBlocks::CLOSED_EYEBLOSSOM()->isOpen());
	}
}
