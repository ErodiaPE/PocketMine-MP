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

namespace pocketmine\network\mcpe;

use PHPUnit\Framework\TestCase;
use pocketmine\block\Block;
use pocketmine\block\inventory\DispenserInventory;
use pocketmine\block\inventory\DropperInventory;
use pocketmine\block\tile\Crafter;
use pocketmine\block\VanillaBlocks;
use pocketmine\crafting\CraftingGrid;
use pocketmine\inventory\ArmorInventory;
use pocketmine\inventory\Inventory;
use pocketmine\inventory\PlayerCursorInventory;
use pocketmine\inventory\PlayerInventory;
use pocketmine\inventory\PlayerOffHandInventory;
use pocketmine\inventory\transaction\action\SlotChangeAction;
use pocketmine\inventory\transaction\TransactionValidationException;
use pocketmine\item\VanillaItems;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\convert\TypeConverter;
use pocketmine\network\mcpe\handler\InGamePacketHandler;
use pocketmine\network\mcpe\handler\ItemStackContainerIdTranslator;
use pocketmine\network\mcpe\protocol\BlockActorDataPacket;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\ContainerOpenPacket;
use pocketmine\network\mcpe\protocol\PlayerToggleCrafterSlotRequestPacket;
use pocketmine\network\mcpe\protocol\types\BlockPosition;
use pocketmine\network\mcpe\protocol\types\inventory\ContainerUIIds;
use pocketmine\network\mcpe\protocol\types\inventory\WindowTypes;
use pocketmine\PlayerStubTrait;
use pocketmine\Server;
use pocketmine\timings\Timings;
use pocketmine\world\Position;
use pocketmine\world\World;

final class CrafterWindowTest extends TestCase{
	use PlayerStubTrait;

	private ?Inventory $window = null;

	/** @var \SplQueue<ClientboundPacket> */
	private \SplQueue $packets;

	protected function setUp() : void{
		$this->packets = new \SplQueue();
	}

	private function getCurrentWindow() : ?Inventory{
		return $this->window;
	}

	public function testCrafterSlotRequestsUseTheOpenBlockAndSynchronizeTheMask() : void{
		Timings::init();
		$world = self::createMock(World::class);
		$world->method("isLoaded")->willReturn(true);
		$tile = new Crafter($world, new Vector3(12, 64, 18));
		$position = BlockPosition::fromVector3($tile->getPosition());
		$currentTile = $tile;
		$world->method("getTile")->willReturnCallback(static function() use (&$currentTile) : Crafter{
			return $currentTile;
		});
		$block = VanillaBlocks::CRAFTER();
		$world->method("getBlock")->willReturnCallback(static function() use (&$block) : Block{
			return $block;
		});

		$player = self::createPlayerStub();
		$server = self::createStub(Server::class);
		$server->method("getExperiments")->willReturn(new BedrockExperiments([], self::createStub(\Logger::class)));
		$player->method("getServer")->willReturn($server);
		$this->window = $inventory = $tile->getInventory();
		$inventory->setItem(1, VanillaItems::APPLE()->setCount(3));
		$player->method("getCurrentWindow")->willReturnCallback($this->getCurrentWindow(...));
		$player->method("getWorld")->willReturn($world);
		$inReach = true;
		$player->method("canInteract")->willReturnCallback(static function() use (&$inReach) : bool{
			return $inReach;
		});
		$playerInventory = new PlayerInventory($player);
		$player->method("getInventory")->willReturn($playerInventory);
		$player->method("getOffHandInventory")->willReturn(new PlayerOffHandInventory($player));
		$player->method("getArmorInventory")->willReturn(new ArmorInventory($player));
		$player->method("getCursorInventory")->willReturn(new PlayerCursorInventory($player));
		$player->method("getCraftingGrid")->willReturn(new class(CraftingGrid::SIZE_SMALL) extends CraftingGrid{});

		$session = self::createMock(NetworkSession::class);
		$session->method("getTypeConverter")->willReturn(TypeConverter::getInstance());
		$session->method("getLogger")->willReturn(new \PrefixedLogger(self::createStub(\Logger::class), "test"));

		$session->method("sendDataPacket")->willReturnCallback(function(ClientboundPacket $packet) : bool{
			$this->packets->enqueue($packet);
			return true;
		});
		$world->expects(self::exactly(2))->method("broadcastPacketToViewers")->willReturnCallback(
			function(Vector3 $at, ClientboundPacket $packet) use ($position) : void{
				self::assertTrue(BlockPosition::fromVector3($at)->equals($position));
				self::assertInstanceOf(BlockActorDataPacket::class, $packet);
				$this->packets->enqueue($packet);
			}
		);
		$world->expects(self::exactly(2))->method("notifyComparatorUpdate")->with($tile->getPosition());

		$manager = new InventoryManager($player, $session);
		$handler = new InGamePacketHandler($player, $session, $manager);
		$request = PlayerToggleCrafterSlotRequestPacket::create($position, 2, true);
		self::assertFalse($handler->handlePlayerToggleCrafterSlotRequest($request));
		$manager->onCurrentWindowChange($inventory);

		$packet = $this->packets[0];
		self::assertInstanceOf(ContainerOpenPacket::class, $packet);
		self::assertSame(WindowTypes::CRAFTER, $packet->windowType);
		self::assertTrue($packet->blockPosition->equals($position));
		self::assertMask(0, $this->packets[1]);
		self::assertSame(
			[$inventory, 2],
			$manager->locateWindowAndSlot(...ItemStackContainerIdTranslator::translate(ContainerUIIds::LEVEL_ENTITY, $manager->getCurrentWindowId(), 2))
		);

		$this->window = null;
		self::assertFalse($handler->handlePlayerToggleCrafterSlotRequest($request));
		$this->window = $inventory;
		$inReach = false;
		self::assertFalse($handler->handlePlayerToggleCrafterSlotRequest($request));
		self::assertNull($manager->locateWindowAndSlot($manager->getCurrentWindowId(), 2));
		$inReach = true;
		self::assertFalse($handler->handlePlayerToggleCrafterSlotRequest(PlayerToggleCrafterSlotRequestPacket::create(new BlockPosition(13, 64, 18), 2, true)));
		$currentTile = new Crafter($world, $tile->getPosition());
		self::assertFalse($handler->handlePlayerToggleCrafterSlotRequest($request), "A replacement tile must not use the stale window");
		$currentTile = $tile;
		$block = VanillaBlocks::AIR();
		self::assertFalse($handler->handlePlayerToggleCrafterSlotRequest($request));
		$block = VanillaBlocks::CRAFTER();
		self::assertCount(4, $this->packets);
		self::assertMask(0, $tile->createDisabledSlotsUpdatePacket());

		$playerInventory->setItem(0, VanillaItems::STICK());
		self::assertTrue($handler->handlePlayerToggleCrafterSlotRequest(PlayerToggleCrafterSlotRequestPacket::create($position, 1, true)));
		self::assertTrue($handler->handlePlayerToggleCrafterSlotRequest(PlayerToggleCrafterSlotRequestPacket::create($position, 255, true)));
		self::assertMask(0, $this->packets[4]);
		self::assertMask(0, $this->packets[5]);
		self::assertSame(3, $inventory->getItem(1)->getCount());
		self::assertFalse($inventory->isSlotDisabled(1));

		$spawnCompound = $tile->getSerializedSpawnCompound();
		self::assertTrue($handler->handlePlayerToggleCrafterSlotRequest($request));
		self::assertTrue($handler->handlePlayerToggleCrafterSlotRequest($request));
		self::assertMask(1 << 2, $this->packets[6]);
		self::assertSame(1 << 2, $tile->saveNBT()->getShort("disabled_slots"));
		self::assertNotSame($spawnCompound, $tile->getSerializedSpawnCompound());
		self::assertCount(7, $this->packets);

		$insert = new SlotChangeAction($inventory, 2, VanillaItems::AIR(), VanillaItems::STICK());
		try{
			$insert->validate($player);
			self::fail("A transaction cannot add an item to a disabled slot");
		}catch(TransactionValidationException $e){
			self::assertStringContainsString("Crafter slot 2 is disabled", $e->getMessage());
		}
		self::assertTrue($inventory->isSlotEmpty(2));
		self::assertSame(1, $playerInventory->getItem(0)->getCount());

		self::assertTrue($handler->handlePlayerToggleCrafterSlotRequest(PlayerToggleCrafterSlotRequestPacket::create($position, 2, false)));
		self::assertMask(0, $this->packets[7]);
		self::assertFalse($inventory->isSlotDisabled(2));
		$insert->validate($player);
	}

	private static function assertMask(int $expected, ClientboundPacket $packet) : void{
		self::assertInstanceOf(BlockActorDataPacket::class, $packet);
		self::assertSame($expected, $packet->nbt->getRoot()->getShort("disabled_slots"));
	}

	public function testDispenserAndDropperUseTheirOwnWindowTypes() : void{
		$world = self::createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$position = new Position(0, 64, 0, $world);
		foreach([
			[new DispenserInventory($position), WindowTypes::DISPENSER],
			[new DropperInventory($position), WindowTypes::DROPPER]
		] as [$inventory, $expected]){
			$open = (new \ReflectionMethod(InventoryManager::class, "createContainerOpen"))->invoke(null, 3, $inventory);
			self::assertIsArray($open);
			self::assertCount(1, $open);
			self::assertInstanceOf(ContainerOpenPacket::class, $open[0]);
			self::assertSame($expected, $open[0]->windowType);
			self::assertSame(9, $inventory->getSize());
			self::assertSame([3, 8], ItemStackContainerIdTranslator::translate(ContainerUIIds::LEVEL_ENTITY, 3, 8));
		}
	}
}
