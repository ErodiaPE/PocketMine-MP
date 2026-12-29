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
use pocketmine\block\VanillaBlocks;
use pocketmine\inventory\Hand;
use pocketmine\inventory\PlayerInventory;
use pocketmine\item\VanillaItems;
use pocketmine\math\Vector3;
use pocketmine\PlayerStubTrait;
use pocketmine\Server;
use pocketmine\timings\Timings;
use pocketmine\world\World;

final class HappyGhastTest extends TestCase{
	use PlayerStubTrait;

	private World $world;
	private Location $location;

	protected function setUp() : void{
		Timings::init();
		$this->world = self::createStub(World::class);
		$this->world->method("getServer")->willReturn(self::createStub(Server::class));
		$this->world->method("isLoaded")->willReturn(true);
		$this->world->method("getBlockAt")->willReturn(VanillaBlocks::AIR());
		$this->world->method("getMinY")->willReturn(-64);
		$this->world->method("getMaxY")->willReturn(320);
		$this->location = new Location(0.5, 65, 0.5, $this->world, 0, 0);
	}

	public function testReloadedGhastlingGrowsAfterRemainingTicks() : void{
		$ghastling = new HappyGhast($this->location);
		$ghastling->setBaby(true);
		$ghastling->onUpdate(5000);
		$saved = $ghastling->saveNBT();
		$ghastling->close();

		$loaded = EntityFactory::getInstance()->createFromData($this->world, $saved);
		self::assertInstanceOf(HappyGhast::class, $loaded);
		try{
			self::assertTrue($loaded->isBaby());
			self::assertFalse($loaded->hasGravity());
			$loaded->onUpdate(HappyGhast::GROWTH_TICKS - 5001);
			self::assertTrue($loaded->isBaby());
			$loaded->onUpdate(HappyGhast::GROWTH_TICKS - 5000);
			self::assertFalse($loaded->isBaby());
			self::assertSame(4.0, $loaded->getSize()->getWidth());
			self::assertSame(20, $loaded->getMaxHealth());
		}finally{
			$loaded->close();
		}
	}

	public function testSnowballInteractionConsumesOneAndSpeedsUpGrowth() : void{
		$player = self::createPlayerStub();
		$inventory = new PlayerInventory($player);
		$player->method("getInventory")->willReturn($inventory);
		$player->method("getInteractionHand")->willReturn(Hand::MAINHAND);
		$player->method("hasFiniteResources")->willReturn(true);
		$inventory->setItemInHand(VanillaItems::SNOWBALL()->setCount(2));
		$ghastling = new HappyGhast($this->location);
		$ghastling->setBaby(true);
		try{
			self::assertTrue($ghastling->onInteract($player, Vector3::zero()));
			self::assertSame(1, $inventory->getItemInHand()->getCount());
			$remaining = HappyGhast::GROWTH_TICKS - 2400;
			$ghastling->onUpdate($remaining - 1);
			self::assertTrue($ghastling->isBaby());
			$ghastling->onUpdate($remaining);
			self::assertFalse($ghastling->isBaby());
			self::assertFalse($ghastling->onInteract($player, Vector3::zero()));
			self::assertSame(1, $inventory->getItemInHand()->getCount());

			$ghastling->setBaby(true);
			$inventory->setItemInHand(VanillaItems::SNOWBALL()->setCount(11));
			for($i = 0; $i < 9; ++$i){
				self::assertTrue($ghastling->onInteract($player, Vector3::zero()));
				self::assertTrue($ghastling->isBaby());
			}
			self::assertTrue($ghastling->onInteract($player, Vector3::zero()));
			self::assertFalse($ghastling->isBaby());
			self::assertSame(1, $inventory->getItemInHand()->getCount());
		}finally{
			$ghastling->close();
		}
	}
}
