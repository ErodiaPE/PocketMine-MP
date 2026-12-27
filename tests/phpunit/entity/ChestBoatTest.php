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

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\item\BoatType;
use pocketmine\item\Item;
use pocketmine\item\VanillaItems;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\InventoryManager;
use pocketmine\network\mcpe\protocol\ContainerOpenPacket;
use pocketmine\network\mcpe\protocol\types\inventory\WindowTypes;
use pocketmine\player\Player;
use pocketmine\Server;
use pocketmine\timings\Timings;
use pocketmine\world\World;
use function array_keys;

final class ChestBoatTest extends TestCase{
	private World&MockObject $world;
	private Location $location;

	protected function setUp() : void{
		Timings::init();
		$this->world = self::createMock(World::class);
		$this->world->method("getServer")->willReturn(self::createStub(Server::class));
		$this->world->method("isLoaded")->willReturn(true);
		$this->world->method("isGameRuleEnabled")->willReturn(true);
		$this->location = new Location(0.5, 65, 0.5, $this->world, 0, 0);
	}

	public function testContentsAndBoatTypeSurviveReload() : void{
		$boat = new ChestBoat($this->location, boatType: BoatType::BIRCH);
		$inventory = $boat->getInventory();
		self::assertSame(27, $inventory->getSize());
		$item = VanillaItems::APPLE()->setCount(3)->setCustomName("Cargo");
		$inventory->setItem(26, $item);

		$nbt = $boat->saveNBT();
		$this->world->expects(self::never())->method("dropItem");
		$boat->close();
		$loadedBoat = EntityFactory::getInstance()->createFromData($this->world, $nbt);
		self::assertInstanceOf(ChestBoat::class, $loadedBoat);
		self::assertSame(BoatType::BIRCH, $loadedBoat->getBoatType());
		self::assertSame([26], array_keys($loadedBoat->getInventory()->getContents()));
		self::assertTrue($loadedBoat->getInventory()->getItem(26)->equalsExact($item));
		$loadedBoat->close();
	}

	public function testLethalDamageBeforeFirstTickReleasesHullAndCargoOnce() : void{
		$boat = new ChestBoat($this->location, boatType: BoatType::BAMBOO);
		$boat->setNameTag("Ferry");
		$boat->getInventory()->setItem(1, VanillaItems::APPLE());
		$drops = [];
		$this->world->method("dropItem")->willReturnCallback(static function(Vector3 $position, Item $drop) use (&$drops) : null{
			$drops[] = $drop;
			return null;
		});
		$boat->attack(new EntityDamageEvent($boat, EntityDamageEvent::CAUSE_LAVA, 4));
		self::assertFalse($boat->isAlive());
		self::assertFalse($boat->canSaveWithChunk());
		$boat->kill();
		$boat->close();
		self::assertCount(2, $drops);
		self::assertTrue($drops[0]->equalsExact(VanillaItems::APPLE()));
		self::assertTrue($drops[1]->equalsExact(VanillaItems::BAMBOO_CHEST_RAFT()->setCustomName("Ferry")));
	}

	public function testDestructionDropsCargoOnceAndClosesWindow() : void{
		$boat = new ChestBoat($this->location);
		$inventory = $boat->getInventory();
		$viewer = self::createMock(Player::class);
		(new \ReflectionProperty(Entity::class, "closed"))->setValue($viewer, true);
		(new \ReflectionProperty(Player::class, "logger"))->setValue($viewer, new \PrefixedLogger(self::createStub(\Logger::class), "test"));
		$viewer->method("getCurrentWindow")->willReturn($inventory);
		$viewer->expects(self::once())->method("removeCurrentWindow");
		$item = VanillaItems::APPLE()->setCount(5);
		$inventory->setItem(8, $item);
		$inventory->onOpen($viewer);

		$cargoDrops = [];
		$this->world->method("dropItem")->willReturnCallback(static function(Vector3 $position, Item $drop) use (&$cargoDrops) : null{
			if($drop->getTypeId() === VanillaItems::APPLE()->getTypeId()){
				$cargoDrops[] = $drop;
			}
			return null;
		});
		$boat->kill();
		$boat->kill();
		$boat->close();
		self::assertCount(1, $cargoDrops);
		self::assertTrue($cargoDrops[0]->equalsExact($item));
		self::assertSame([], $inventory->getContents());
		self::assertSame([], $inventory->getViewers());
	}

	public function testPassengerCanOpenWithoutFacingBoatAndDistantPlayerCannotOpen() : void{
		$boat = new ChestBoat($this->location);
		$viewer = self::createMock(Player::class);
		(new \ReflectionProperty(Entity::class, "closed"))->setValue($viewer, true);
		(new \ReflectionProperty(Player::class, "logger"))->setValue($viewer, new \PrefixedLogger(self::createStub(\Logger::class), "test"));
		$viewer->method("getWorld")->willReturn($this->world);
		$viewer->method("isConnected")->willReturn(true);
		$viewer->method("isAlive")->willReturn(true);
		$near = $this->location->add(0, 1, 0);
		$viewer->method("getEyePos")->willReturnOnConsecutiveCalls($near, $near, $this->location->add(9, 0, 0));
		$viewer->method("getVehicle")->willReturn($boat);
		$viewer->expects(self::never())->method("canInteract");
		$viewer->expects(self::once())->method("setCurrentWindow")->with($boat->getInventory())->willReturn(true);

		self::assertTrue($boat->openInventory($viewer));
		self::assertFalse($boat->openInventory($viewer));
		$boat->close();
	}

	public function testWindowPacketTargetsChestBoat() : void{
		$boat = new ChestBoat($this->location);
		$open = new \ReflectionMethod(InventoryManager::class, "createContainerOpen");
		$packets = $open->invoke(null, 5, $boat->getInventory());

		self::assertIsArray($packets);
		self::assertCount(1, $packets);
		self::assertInstanceOf(ContainerOpenPacket::class, $packets[0]);
		self::assertSame(5, $packets[0]->windowId);
		self::assertSame(WindowTypes::CHEST_BOAT, $packets[0]->windowType);
		self::assertSame($boat->getId(), $packets[0]->actorUniqueId);
		$boat->close();
	}
}
