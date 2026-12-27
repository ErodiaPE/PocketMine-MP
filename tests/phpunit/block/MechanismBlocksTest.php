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
use pocketmine\block\utils\CrafterOrientation;
use pocketmine\item\VanillaItems;
use function array_unique;

class MechanismBlocksTest extends TestCase{

	public function testCrafterStatesAreDistinct() : void{
		$ids = [];
		foreach(CrafterOrientation::cases() as $orientation){
			foreach([false, true] as $crafting){
				foreach([false, true] as $triggered){
					$ids[] = VanillaBlocks::CRAFTER()->setOrientation($orientation)->setCrafting($crafting)->setTriggered($triggered)->getStateId();
				}
			}
		}
		self::assertCount(48, array_unique($ids));
	}

	public function testPistonVariantsDropTheirOwnItem() : void{
		foreach([VanillaBlocks::PISTON(), VanillaBlocks::STICKY_PISTON()] as $piston){
			$drops = $piston->getDrops(VanillaItems::AIR());
			self::assertCount(1, $drops);
			self::assertTrue($drops[0]->equals($piston->asItem()));
		}
		self::assertTrue(VanillaBlocks::STICKY_PISTON_ARM_COLLISION()->asItem()->equals(VanillaBlocks::STICKY_PISTON()->asItem()));
	}

	public function testTechnicalBlocksDropNothing() : void{
		foreach([VanillaBlocks::PISTON_ARM_COLLISION(), VanillaBlocks::STICKY_PISTON_ARM_COLLISION(), VanillaBlocks::MOVING_BLOCK()] as $block){
			self::assertSame([], $block->getDrops(VanillaItems::DIAMOND_PICKAXE()));
		}
	}
}
