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
use pocketmine\block\VanillaBlocks;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\inventory\CallbackInventoryListener;
use pocketmine\inventory\Hand;
use pocketmine\inventory\Inventory;
use pocketmine\inventory\PlayerInventory;
use pocketmine\inventory\transaction\action\validator\CallbackSlotValidator;
use pocketmine\inventory\transaction\TransactionValidationException;
use pocketmine\item\ArmorStand as ArmorStandItem;
use pocketmine\item\Item;
use pocketmine\item\ItemUseResult;
use pocketmine\item\VanillaItems;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\convert\TypeConverter;
use pocketmine\network\mcpe\NetworkSession;
use pocketmine\network\mcpe\protocol\AddActorPacket;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\MobArmorEquipmentPacket;
use pocketmine\network\mcpe\protocol\MobEquipmentPacket;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use pocketmine\network\mcpe\protocol\types\entity\IntMetadataProperty;
use pocketmine\network\mcpe\protocol\types\inventory\ContainerIds;
use pocketmine\player\Player;
use pocketmine\Server;
use pocketmine\timings\Timings;
use pocketmine\world\World;

final class ArmorStandTest extends TestCase{
	private World&MockObject $world;
	/** @var list<ArmorStand> */
	private array $stands = [];
	/** @var (\Closure() : void)|null */
	private ?\Closure $onPlaced = null;

	protected function setUp() : void{
		Timings::init();
		$this->world = self::createMock(World::class);
		$this->world->method("getServer")->willReturn(self::createStub(Server::class));
		$this->world->method("isLoaded")->willReturn(true);
		$this->world->method("isGameRuleEnabled")->willReturn(true);
		$this->world->method("isChunkLoaded")->willReturn(true);
		$this->world->method("isInWorld")->willReturn(true);
		$this->world->method("addEntity")->willReturnCallback(function(Entity $entity) : void{
			if($entity instanceof ArmorStand){
				$this->stands[] = $entity;
				if($this->onPlaced !== null){
					($this->onPlaced)();
				}
			}
		});
	}

	protected function tearDown() : void{
		foreach($this->stands as $stand){
			$stand->close();
		}
	}

	private function makePlayer(bool $sneaking = false, ?NetworkSession $session = null) : Player{
		$player = self::createStub(Player::class);
		(new \ReflectionProperty(Entity::class, "closed"))->setValue($player, true);
		(new \ReflectionProperty(Player::class, "logger"))->setValue($player, new \PrefixedLogger(self::createStub(\Logger::class), "test"));
		$player->method("canInteract")->willReturn(true);
		$player->method("getWorld")->willReturn($this->world);
		$player->method("getLocation")->willReturn(new Location(0, 64, 0, $this->world, 39, 0));
		$player->method("getInteractionHand")->willReturn(Hand::MAINHAND);
		$player->method("getInventory")->willReturn(new PlayerInventory($player));
		$player->method("isSneaking")->willReturn($sneaking);
		$player->method("hasFiniteResources")->willReturn(true);
		$player->method("hasReceivedChunk")->willReturn(true);
		if($session !== null){
			$player->method("getNetworkSession")->willReturn($session);
		}
		return $player;
	}

	public function testNameTagUsesOnlyOneItemAndDoesNotEquipTheStand() : void{
		$player = $this->makePlayer();
		$stand = $this->makeStand();
		$player->getInventory()->setItemInHand(VanillaItems::NAME_TAG()->setCustomName("Display")->setCount(2));
		$method = new \ReflectionMethod(Player::class, "interactEntity");
		self::assertTrue($method->invoke($player, $stand, Vector3::zero()));
		self::assertSame("Display", $stand->getNameTag());
		self::assertSame(1, $player->getInventory()->getItemInHand()->getCount());
		self::assertCount(0, $stand->saveNBT()->getListTag("Equipment") ?? []);
	}

	private function makeStand() : ArmorStand{
		return new ArmorStand(new Location(0.5, 65, 0.5, $this->world, 225, 0));
	}

	public function testPlacementAccountsForSelectionChanges() : void{
		$player = $this->makePlayer();
		$inventory = $player->getInventory();
		$item = VanillaItems::ARMOR_STAND()->setCount(2);
		self::assertInstanceOf(ArmorStandItem::class, $item);
		$inventory->setItemInHand($item);
		$inventory->setItem(1, $item);
		$clicked = VanillaBlocks::STONE();
		$clicked->position($this->world, 0, 64, 0);
		$target = VanillaBlocks::AIR();
		$target->position($this->world, 0, 65, 0);
		$this->world->method("getBlockAt")->willReturn(VanillaBlocks::AIR());
		$this->onPlaced = static function() use ($inventory) : void{
			$inventory->setHeldItemIndex(1);
		};
		$returned = [];
		self::assertSame(ItemUseResult::FAIL, $item->onInteractBlock($player, $target, $clicked, Facing::UP, Vector3::zero(), $returned));
		self::assertTrue($this->stands[0]->isClosed());
		self::assertSame(2, $inventory->getItem(0)->getCount());
		self::assertSame(2, $inventory->getItem(1)->getCount());

		$this->onPlaced = null;
		$inventory->setHeldItemIndex(0);
		$inventory->getListeners()->add(CallbackInventoryListener::onAnyChange(static function(Inventory $changed) use ($inventory) : void{
			self::assertSame($changed, $inventory);
			$inventory->setHeldItemIndex(1);
		}));
		self::assertSame(ItemUseResult::SUCCESS, $item->onInteractBlock($player, $target, $clicked, Facing::UP, Vector3::zero(), $returned));
		self::assertSame(225.0, $this->stands[1]->getLocation()->yaw);
		self::assertSame(1, $inventory->getItem(0)->getCount());
		self::assertSame(2, $inventory->getItemInHand()->getCount());
	}

	public function testPoseEquipmentAndRotationSurviveEntityFactoryReload() : void{
		$stand = $this->makeStand();
		$player = $this->makePlayer();
		$inventory = $player->getInventory();
		$inventory->setItemInHand(VanillaItems::DIAMOND_HELMET());
		self::assertTrue($stand->onInteract($player, new Vector3(0.5, 65, 0.5)));
		$inventory->setItemInHand(VanillaItems::STICK()->setCount(2));
		self::assertTrue($stand->onInteract($player, new Vector3(0.5, 65, 0.5)));
		self::assertSame(1, $inventory->getItemInHand()->getCount());
		$inventory->setItemInHand(VanillaItems::SHIELD());
		self::assertTrue($stand->onInteract($player, new Vector3(0.5, 65, 0.5)));
		self::assertTrue($inventory->getItemInHand()->isNull());

		$stand->setPoseIndex(ArmorStand::POSE_COUNT - 1);
		$sneakingPlayer = $this->makePlayer(sneaking: true);
		self::assertTrue($stand->onInteract($sneakingPlayer, new Vector3(0.5, 65, 0.5)));
		self::assertSame(0, $stand->getPoseIndex());
		self::assertTrue($stand->onInteract($sneakingPlayer, new Vector3(0.5, 65, 0.5)));
		$stand->setRotation(180, 0);
		$reloaded = EntityFactory::getInstance()->createFromData($this->world, $stand->saveNBT());
		self::assertInstanceOf(ArmorStand::class, $reloaded);
		self::assertSame(1, $reloaded->getPoseIndex());
		self::assertSame(180.0, $reloaded->getLocation()->yaw);
		$packets = [];
		$converter = TypeConverter::getInstance();
		$session = self::createStub(NetworkSession::class);
		$session->method("getTypeConverter")->willReturn($converter);
		$session->method("sendDataPacket")->willReturnCallback(static function(ClientboundPacket $packet) use (&$packets) : bool{
			$packets[] = $packet;
			return true;
		});
		$viewer = $this->makePlayer(session: $session);
		$reloaded->spawnTo($viewer);
		[$spawnPacket, $mainHandPacket, $offHandPacket, $armorPacket] = $packets;
		self::assertInstanceOf(AddActorPacket::class, $spawnPacket);
		self::assertEquals(new IntMetadataProperty(1), $spawnPacket->metadata[EntityMetadataProperties::ARMOR_STAND_POSE_INDEX]);
		self::assertInstanceOf(MobEquipmentPacket::class, $mainHandPacket);
		self::assertInstanceOf(MobEquipmentPacket::class, $offHandPacket);
		self::assertInstanceOf(MobArmorEquipmentPacket::class, $armorPacket);
		self::assertSame(ContainerIds::INVENTORY, $mainHandPacket->windowId);
		self::assertSame(ContainerIds::OFFHAND, $offHandPacket->windowId);
		self::assertEquals($converter->coreItemStackToNet(VanillaItems::STICK()), $mainHandPacket->item->getItemStack());
		self::assertEquals($converter->coreItemStackToNet(VanillaItems::SHIELD()), $offHandPacket->item->getItemStack());
		self::assertEquals($converter->coreItemStackToNet(VanillaItems::DIAMOND_HELMET()), $armorPacket->head->getItemStack());
		$reloaded->despawnFrom($viewer);

		self::assertTrue($reloaded->onInteract($player, new Vector3(0.5, 66.8, 0.5)));
		self::assertTrue($inventory->getItemInHand()->equalsExact(VanillaItems::DIAMOND_HELMET()));
		$inventory->clear(0);
		self::assertTrue($reloaded->onInteract($player, new Vector3(0.5, 65, 0.5)));
		self::assertTrue($inventory->getItemInHand()->equalsExact(VanillaItems::STICK()));
		$inventory->clear(0);
		self::assertTrue($reloaded->onInteract($player, new Vector3(0.5, 65, 0.5)));
		self::assertTrue($inventory->getItemInHand()->equalsExact(VanillaItems::SHIELD()));
	}

	public function testSlotValidatorCannotCommitAfterChangingHeldItem() : void{
		$stand = $this->makeStand();
		$player = $this->makePlayer();
		$inventory = $player->getInventory();
		$inventory->setItemInHand(VanillaItems::STICK());
		self::assertTrue($stand->onInteract($player, new Vector3(0.5, 65, 0.5)));
		$validator = new CallbackSlotValidator(static function(Inventory $inv, Item $item, int $slot) use ($stand, $player) : ?TransactionValidationException{
			$inv->setItem($slot, VanillaItems::APPLE());
			self::assertFalse($stand->onInteract($player, new Vector3(0.5, 65, 0.5)));
			return null;
		});
		$inventory->getSlotValidators()->add($validator);
		self::assertFalse($stand->onInteract($player, new Vector3(0.5, 65, 0.5)));
		self::assertTrue($inventory->getItemInHand()->equalsExact(VanillaItems::APPLE()));
		$inventory->getSlotValidators()->remove($validator);
		$inventory->clear(0);
		self::assertTrue($stand->onInteract($player, new Vector3(0.5, 65, 0.5)));
		self::assertTrue($inventory->getItemInHand()->equalsExact(VanillaItems::STICK()));
	}

	public function testWithdrawalCanBreakTheStandWithoutDroppingTheWithdrawnItem() : void{
		$stand = $this->makeStand();
		$player = $this->makePlayer();
		$inventory = $player->getInventory();
		$inventory->setItemInHand(VanillaItems::APPLE());
		self::assertTrue($stand->onInteract($player, new Vector3(0.5, 65, 0.5)));
		$inventory->setItemInHand(VanillaItems::IRON_HELMET());
		self::assertTrue($stand->onInteract($player, new Vector3(0.5, 65, 0.5)));

		$drops = [];
		$this->world->method("dropItem")->willReturnCallback(static function(Vector3 $position, Item $item) use (&$drops) : null{
			$drops[] = $item->getTypeId();
			return null;
		});
		$inventory->getListeners()->add(CallbackInventoryListener::onAnyChange(static function(Inventory $inv) use ($stand, $player) : void{
			self::assertTrue($inv->getItem(0)->equalsExact(VanillaItems::APPLE()));
			self::assertFalse($stand->onInteract($player, new Vector3(0.5, 66.8, 0.5)));
			$stand->attack(new EntityDamageEvent($stand, EntityDamageEvent::CAUSE_LAVA, 1));
		}));
		self::assertTrue($stand->onInteract($player, new Vector3(0.5, 65, 0.5)));
		self::assertFalse($stand->isAlive());
		self::assertFalse($stand->canSaveWithChunk());
		self::assertSame([VanillaItems::ARMOR_STAND()->getTypeId(), VanillaItems::IRON_HELMET()->getTypeId()], $drops);
	}
}
