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

namespace pocketmine\player;

use PHPUnit\Framework\TestCase;
use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pocketmine\block\VanillaBlocks;
use pocketmine\entity\animation\ArmSwingAnimation;
use pocketmine\entity\Attribute;
use pocketmine\entity\AttributeMap;
use pocketmine\entity\effect\EffectInstance;
use pocketmine\entity\effect\EffectManager;
use pocketmine\entity\effect\VanillaEffects;
use pocketmine\entity\Entity;
use pocketmine\entity\Human;
use pocketmine\entity\HungerManager;
use pocketmine\entity\Living;
use pocketmine\entity\Location;
use pocketmine\entity\projectile\Arrow;
use pocketmine\entity\projectile\IceBall;
use pocketmine\event\entity\EntityDamageByBlockEvent;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\event\entity\ProjectileLaunchEvent;
use pocketmine\event\EventPriority;
use pocketmine\event\HandlerListManager;
use pocketmine\event\inventory\InventoryTransactionEvent;
use pocketmine\event\RegisteredListener;
use pocketmine\inventory\ArmorInventory;
use pocketmine\inventory\Hand;
use pocketmine\inventory\PlayerInventory;
use pocketmine\inventory\PlayerOffHandInventory;
use pocketmine\inventory\transaction\action\SlotChangeAction;
use pocketmine\inventory\transaction\InventoryTransaction;
use pocketmine\inventory\transaction\TransactionValidationException;
use pocketmine\item\enchantment\EnchantmentInstance;
use pocketmine\item\enchantment\VanillaEnchantments;
use pocketmine\item\FilledMap;
use pocketmine\item\FishingRod;
use pocketmine\item\Item;
use pocketmine\item\Shield;
use pocketmine\item\VanillaItems;
use pocketmine\math\Facing;
use pocketmine\math\Vector2;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\BedrockExperiments;
use pocketmine\network\mcpe\convert\TypeConverter;
use pocketmine\network\mcpe\handler\InGamePacketHandler;
use pocketmine\network\mcpe\InventoryManager;
use pocketmine\network\mcpe\NetworkSession;
use pocketmine\network\mcpe\protocol\ActorEventPacket;
use pocketmine\network\mcpe\protocol\AnimatePacket;
use pocketmine\network\mcpe\protocol\InventoryTransactionPacket;
use pocketmine\network\mcpe\protocol\PlayerActionPacket;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\serializer\BitSet;
use pocketmine\network\mcpe\protocol\types\ActorEvent;
use pocketmine\network\mcpe\protocol\types\BlockPosition;
use pocketmine\network\mcpe\protocol\types\InputMode;
use pocketmine\network\mcpe\protocol\types\InteractionMode;
use pocketmine\network\mcpe\protocol\types\inventory\HandSlot;
use pocketmine\network\mcpe\protocol\types\inventory\ItemStack;
use pocketmine\network\mcpe\protocol\types\inventory\ItemStackWrapper;
use pocketmine\network\mcpe\protocol\types\inventory\PredictedResult;
use pocketmine\network\mcpe\protocol\types\inventory\ReleaseItemTransactionData;
use pocketmine\network\mcpe\protocol\types\inventory\TriggerType;
use pocketmine\network\mcpe\protocol\types\inventory\UseItemOnEntityTransactionData;
use pocketmine\network\mcpe\protocol\types\inventory\UseItemTransactionData;
use pocketmine\network\mcpe\protocol\types\ItemInteractionData;
use pocketmine\network\mcpe\protocol\types\PlayerAction;
use pocketmine\network\mcpe\protocol\types\PlayerAuthInputFlags;
use pocketmine\network\mcpe\protocol\types\PlayMode;
use pocketmine\plugin\Plugin;
use pocketmine\Server;
use pocketmine\timings\Timings;
use pocketmine\timings\TimingsHandler;
use pocketmine\world\Dimension;
use pocketmine\world\sound\IceBallThrowSound;
use pocketmine\world\World;
use pocketmine\world\WorldManager;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Filesystem\Filesystem;
use function bin2hex;
use function glob;
use function mkdir;
use function random_bytes;
use function sys_get_temp_dir;

final class OffHandTest extends TestCase{
	private int $tick = 0;

	private function player(GameMode $gameMode, bool $parity = true, ?World $world = null, float $z = 0, string $dataPath = "") : Player{
		$server = self::createStub(Server::class);
		$server->method("getDataPath")->willReturn($dataPath);
		$server->method("getTick")->willReturnCallback(fn() => $this->tick);
		$server->method("getExperiments")->willReturn(new BedrockExperiments(["offhand_parity" => $parity], self::createStub(\Logger::class)));
		return new class($server, $gameMode, $world, $z) extends Player{
			/** @phpstan-ignore constructor.missingParentCall (test double) */
			public function __construct(Server $server, GameMode $gameMode, ?World $world, float $z){
				$this->id = 1;
				$this->uuid = Uuid::uuid4();
				$this->server = $server;
				$this->gamemode = $gameMode;
				$this->location = new Location(0, 64, $z, $world, 0, 0);
				$this->size = $this->getInitialSizeInfo();
				$this->attributeMap = new AttributeMap();
				$this->addAttributes();
				$this->effectManager = new EffectManager($this);
				$this->hungerManager = new HungerManager($this);
				$this->silent = true;
				$this->inventory = new PlayerInventory($this);
				$this->inventory->setHeldItemIndex(3);
				$this->offHandInventory = new PlayerOffHandInventory($this);
				$this->armorInventory = new ArmorInventory($this);
			}

			public function setRotation(float $yaw, float $pitch) : void{}

			public function isConnected() : bool{ return true; }

			public function handleMovement(Vector3 $newPos) : void{}

			public function __destruct(){}
		};
	}

	private function handler(Player $player) : InGamePacketHandler{
		$session = self::createStub(NetworkSession::class);
		$session->method("getExperiments")->willReturn($player->getServer()->getExperiments());
		$session->method("getTypeConverter")->willReturn(TypeConverter::getInstance());
		return new InGamePacketHandler($player, $session, self::createStub(InventoryManager::class));
	}

	private static function wrapItem(Item $item) : ItemStackWrapper{
		return ItemStackWrapper::legacy(TypeConverter::getInstance()->coreItemStackToNet($item));
	}

	private static function click(HandSlot $hand, int $action = UseItemTransactionData::ACTION_CLICK_AIR, PredictedResult $prediction = PredictedResult::FAILURE, TriggerType $trigger = TriggerType::PLAYER_INPUT) : UseItemTransactionData{
		return UseItemTransactionData::new(
			[], $action, $trigger, new BlockPosition(0, 64, 1), Facing::UP,
			$hand === HandSlot::OFFHAND ? -1 : 3, $hand, ItemStackWrapper::legacy(ItemStack::null()),
			Vector3::zero(), Vector3::zero(), 0, $prediction, 0
		);
	}

	private static function input(?UseItemTransactionData $interaction, int $tick = 1) : PlayerAuthInputPacket{
		$flags = new BitSet(PlayerAuthInputFlags::NUMBER_OF_FLAGS);
		$flags->set(PlayerAuthInputFlags::SWAP_OFFHAND, $interaction === null);
		return PlayerAuthInputPacket::create(
			Vector3::zero(), 0, 0, 0, 0, 0, $flags, InputMode::MOUSE_KEYBOARD, PlayMode::NORMAL,
			InteractionMode::CROSSHAIR, new Vector2(0, 0), $tick, Vector3::zero(),
			$interaction !== null ? new ItemInteractionData(1, null, $interaction) : null,
			null, null, null, 0, 0, Vector3::zero(), new Vector2(0, 0)
		);
	}

	private static function assertItem(Item $expected, Item $actual) : void{
		self::assertTrue($expected->equalsExact($actual), "Expected $expected, got $actual");
	}

	public function testSwapKeepsStacksAndSelectedSlot() : void{
		$player = $this->player(GameMode::SURVIVAL);
		$main = VanillaItems::DIAMOND_SWORD()->setDamage(12)->setCustomName("Main");
		$off = VanillaItems::APPLE()->setCount(5)->setCustomName("Off")->setLore(["lore"]);
		$player->getInventory()->setItemInHand($main);
		$player->getOffHandInventory()->setItem(0, $off);

		self::assertTrue($player->swapOffHand());

		self::assertSame(3, $player->getInventory()->getHeldItemIndex());
		self::assertItem($off, $player->getInventory()->getItemInHand());
		self::assertItem($main, $player->getOffHandInventory()->getItem(0));
	}

	public function testSwapWithEmptyHand() : void{
		$player = $this->player(GameMode::SURVIVAL);
		//Both slots have index zero, but belong to different inventories.
		$player->getInventory()->setHeldItemIndex(0);
		$item = VanillaItems::APPLE()->setCount(7)->setCustomName("Food");
		$player->getInventory()->setItemInHand($item);

		self::assertTrue($player->swapOffHand());
		self::assertTrue($player->getInventory()->getItemInHand()->isNull());
		self::assertItem($item, $player->getOffHandInventory()->getItem(0));

		self::assertTrue($player->swapOffHand());
		self::assertItem($item, $player->getInventory()->getItemInHand());
		self::assertTrue($player->getOffHandInventory()->getItem(0)->isNull());
	}

	public function testSpectatorCannotSwap() : void{
		$player = $this->player(GameMode::SPECTATOR);
		$item = VanillaItems::APPLE();
		$player->getInventory()->setItemInHand($item);

		self::assertFalse($player->swapOffHand());
		self::assertItem($item, $player->getInventory()->getItemInHand());
		self::assertTrue($player->getOffHandInventory()->getItem(0)->isNull());
	}

	public function testEquipArmorFromOffHand() : void{
		$player = $this->player(GameMode::SURVIVAL);
		$main = VanillaItems::DIAMOND_SWORD()->setCustomName("Main");
		$helmet = VanillaItems::DIAMOND_HELMET()->setCustomName("New");
		$oldHelmet = VanillaItems::IRON_HELMET()->setCustomName("Old");
		$player->getInventory()->setItemInHand($main);
		$player->getOffHandInventory()->setItem(0, $helmet);
		$player->getArmorInventory()->setHelmet($oldHelmet);

		self::assertTrue($player->withInteractionHand(Hand::OFFHAND, $player->useHeldItem(...)));

		self::assertItem($helmet, $player->getArmorInventory()->getHelmet());
		self::assertItem($oldHelmet, $player->getOffHandInventory()->getItem(0));
		self::assertItem($main, $player->getInventory()->getItemInHand());
		self::assertSame(3, $player->getInventory()->getHeldItemIndex());
		self::assertCount(1, $player->getInventory()->getContents());
	}

	public function testReleaseRejectsWrongHand() : void{
		$player = $this->player(GameMode::CREATIVE);
		self::assertSame(Hand::MAINHAND, $player->getUsingItemHand());
		$player->getOffHandInventory()->setItem(0, VanillaItems::BOW());

		self::assertTrue($player->withInteractionHand(Hand::OFFHAND, $player->useHeldItem(...)));
		self::assertSame(Hand::OFFHAND, $player->getUsingItemHand());
		$player->getInventory()->setItemInHand(VanillaItems::BOW());

		self::assertFalse($player->releaseHeldItem());
		self::assertTrue($player->isUsingItem());
	}

	public function testSwapSignalsAreDeduplicatedAcrossTickBoundary() : void{
		$player = $this->player(GameMode::SURVIVAL);
		$player->getInventory()->setItemInHand($item = VanillaItems::APPLE());
		$handler = $this->handler($player);
		self::assertTrue($handler->handlePlayerAuthInput(self::input(null)));
		self::assertItem($item, $player->getOffHandInventory()->getItemInHand());
		$pos = new BlockPosition(0, 0, 0);
		self::assertTrue($handler->handlePlayerAction(PlayerActionPacket::create(1, PlayerAction::SWAP_OFFHAND, $pos, $pos, 0)));
		self::assertItem($item, $player->getOffHandInventory()->getItemInHand());
		++$this->tick;
		self::assertTrue($handler->handlePlayerAction(PlayerActionPacket::create(1, PlayerAction::SWAP_OFFHAND, $pos, $pos, 0)));
		self::assertItem($item, $player->getOffHandInventory()->getItemInHand());
		self::assertTrue($handler->handlePlayerAuthInput(self::input(null, 2)));
		self::assertItem($item, $player->getInventory()->getItemInHand());
	}

	public function testDistinctSwapInputsCanArriveInOneServerTick() : void{
		$player = $this->player(GameMode::SURVIVAL);
		$player->getInventory()->setItemInHand($item = VanillaItems::APPLE());
		$handler = $this->handler($player);
		$pos = new BlockPosition(0, 0, 0);
		self::assertTrue($handler->handlePlayerAction(PlayerActionPacket::create(1, PlayerAction::SWAP_OFFHAND, $pos, $pos, 0)));
		foreach([10, 10] as $inputTick){
			self::assertTrue($handler->handlePlayerAuthInput(self::input(null, $inputTick)));
			self::assertItem($item, $player->getOffHandInventory()->getItemInHand());
		}
		self::assertTrue($handler->handlePlayerAuthInput(self::input(null, 14)));
		self::assertItem($item, $player->getInventory()->getItemInHand());
	}

	public function testShieldSneakAndUseControls() : void{
		foreach([false, true] as $parity){
			$player = $this->player(GameMode::SURVIVAL, $parity);
			$shield = VanillaItems::SHIELD();
			$player->getInventory()->setItemInHand($shield);
			self::assertTrue($player->swapOffHand());
			$player->setSneaking();
			self::assertSame($parity ? null : Hand::OFFHAND, $player->getRaisedShieldHand());
			$player->setSneaking(false);
			self::assertNull($player->getRaisedShieldHand());
			$handler = $this->handler($player);
			self::assertTrue($handler->handlePlayerAuthInput(self::input(self::click(HandSlot::OFFHAND))));
			self::assertSame($parity ? Hand::OFFHAND : null, $player->getRaisedShieldHand());
			$release = ReleaseItemTransactionData::new([], ReleaseItemTransactionData::ACTION_RELEASE, -1, self::wrapItem($shield), Vector3::zero(), HandSlot::OFFHAND);
			self::assertTrue($handler->handleInventoryTransaction(InventoryTransactionPacket::create(2, null, $release)));
			self::assertNull($player->getRaisedShieldHand());
		}
	}

	private function playerFacingAttacker(Entity $attacker) : Player{
		$manager = self::createStub(WorldManager::class);
		$manager->method("findEntity")->willReturn($attacker);
		$server = self::createStub(Server::class);
		$server->method("getWorldManager")->willReturn($manager);
		$world = self::createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("getServer")->willReturn($server);
		return $this->player(GameMode::SURVIVAL, true, $world);
	}

	public function testOnlyPiercingArrowsBypassARaisedShieldFromTheFront() : void{
		$world = self::createStub(World::class);
		$world->method("getServer")->willReturn(self::createStub(Server::class));
		$world->method("isLoaded")->willReturn(true);
		$arrow = new Arrow(new Location(0, 65, 2, $world, 0, 0), null, false);
		try{
			$arrow->setMotion(new Vector3(0, 0, -1));
			$player = $this->playerFacingAttacker($arrow);
			$player->getOffHandInventory()->setItemInHand(VanillaItems::SHIELD());
			self::assertTrue($player->withInteractionHand(Hand::OFFHAND, $player->useHeldItem(...)));
			$this->tick += Shield::RAISE_TICKS;
			foreach([0, 1] as $level){
				$arrow->setPiercingLevel($level);
				$hit = new EntityDamageByEntityEvent($arrow, $player, EntityDamageEvent::CAUSE_PROJECTILE, 5);
				$player->applyDamageModifiers($hit);
				self::assertSame($level === 0, $hit->isBlockedByShield());
			}
		}finally{
			$arrow->close();
		}
	}

	public function testBlockingProtectsPlayerAndDamagesOnlyRaisedShield() : void{
		$attacker = $this->player(GameMode::SURVIVAL, z: 2);
		$player = $this->playerFacingAttacker($attacker);
		$player->getInventory()->setItemInHand($main = VanillaItems::SHIELD());
		$player->getOffHandInventory()->setItemInHand(VanillaItems::SHIELD());
		self::assertTrue($player->withInteractionHand(Hand::OFFHAND, $player->useHeldItem(...)));
		$early = new EntityDamageByEntityEvent($attacker, $player, EntityDamageEvent::CAUSE_ENTITY_ATTACK, 5);
		$player->applyDamageModifiers($early);
		self::assertFalse($early->isBlockedByShield());
		$this->tick += Shield::RAISE_TICKS;
		$health = $player->getHealth();
		$hit = new EntityDamageByEntityEvent($attacker, $player, EntityDamageEvent::CAUSE_ENTITY_ATTACK, 5);
		$player->attack($hit);
		self::assertTrue($hit->isBlockedByShield());
		self::assertSame($health, $player->getHealth());
		self::assertNull($player->getLastDamageCause());
		self::assertSame(Hand::OFFHAND, $player->getRaisedShieldHand());
		self::assertItem(VanillaItems::SHIELD()->setDamage(5), $player->getOffHandInventory()->getItemInHand());
		self::assertItem($main, $player->getInventory()->getItemInHand());

		$player->getArmorInventory()->setChestplate(VanillaItems::DIAMOND_CHESTPLATE());
		$modified = new EntityDamageByEntityEvent($attacker, $player, EntityDamageEvent::CAUSE_ENTITY_ATTACK, 5);
		$player->applyDamageModifiers($modified);
		self::assertTrue($modified->isBlockedByShield());
		$modified->cancel();
		self::assertFalse($modified->isBlockedByShield());
		$modified->uncancel();
		$modified->setModifier(0, EntityDamageEvent::MODIFIER_SHIELD);
		self::assertGreaterThan(0, $modified->getFinalDamage());
		self::assertLessThan(5, $modified->getFinalDamage());
	}

	public function testExtremeStrengthBreaksAnEnchantedShieldWithoutHurtingThePlayer() : void{
		$attacker = $this->player(GameMode::SURVIVAL, z: 2);
		$attacker->getEffects()->add(new EffectInstance(VanillaEffects::STRENGTH(), amplifier: 255));
		$player = $this->playerFacingAttacker($attacker);
		$shield = VanillaItems::SHIELD();
		$shield->addEnchantment(new EnchantmentInstance(VanillaEnchantments::UNBREAKING(), 3));
		$player->getOffHandInventory()->setItemInHand($shield);
		self::assertTrue($player->withInteractionHand(Hand::OFFHAND, $player->useHeldItem(...)));
		$this->tick += Shield::RAISE_TICKS;
		$health = $player->getHealth();
		$hit = new EntityDamageByEntityEvent($attacker, $player, EntityDamageEvent::CAUSE_ENTITY_ATTACK, 8);
		self::assertGreaterThan(1.0e30, $hit->getFinalDamage());
		$player->attack($hit);
		self::assertTrue($hit->isBlockedByShield());
		self::assertSame($health, $player->getHealth());
		self::assertTrue($player->getOffHandInventory()->getItemInHand()->isNull());
		self::assertNull($player->getRaisedShieldHand());
	}

	public function testShieldBlocksOnlyFrontalBlockExplosions() : void{
		$world = self::createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$player = $this->player(GameMode::SURVIVAL, world: $world);
		$player->getOffHandInventory()->setItemInHand(VanillaItems::SHIELD());
		self::assertTrue($player->withInteractionHand(Hand::OFFHAND, $player->useHeldItem(...)));
		$this->tick += Shield::RAISE_TICKS;
		$anchor = VanillaBlocks::RESPAWN_ANCHOR();
		$anchor->position($world, 0, 64, 2);
		$health = $player->getHealth();
		$front = new EntityDamageByBlockEvent($anchor, $player, EntityDamageEvent::CAUSE_BLOCK_EXPLOSION, 6);
		$player->attack($front);
		self::assertTrue($front->isBlockedByShield());
		self::assertSame($health, $player->getHealth());
		self::assertItem(VanillaItems::SHIELD()->setDamage(6), $player->getOffHandInventory()->getItemInHand());

		$anchor->position($world, 0, 64, -2);
		$back = new EntityDamageByBlockEvent($anchor, $player, EntityDamageEvent::CAUSE_BLOCK_EXPLOSION, 6);
		$player->applyDamageModifiers($back);
		self::assertFalse($back->isBlockedByShield());
	}

	public function testStaleMainHandReleaseCannotSelectOrConsumeAnotherSlot() : void{
		$player = $this->player(GameMode::SURVIVAL);
		$inventory = $player->getInventory();
		$inventory->setItemInHand($active = VanillaItems::POTION()->setCustomName("Active"));
		$inventory->setItem(1, $old = VanillaItems::POTION()->setCustomName("Previous"));
		self::assertTrue($player->useHeldItem());
		$handler = $this->handler($player);
		foreach([ReleaseItemTransactionData::ACTION_CONSUME, ReleaseItemTransactionData::ACTION_RELEASE] as $action){
			$release = ReleaseItemTransactionData::new([], $action, 1, ItemStackWrapper::legacy(ItemStack::null()), Vector3::zero(), HandSlot::MAINHAND);
			self::assertTrue($handler->handleInventoryTransaction(InventoryTransactionPacket::create(0, null, $release)));
			self::assertSame(3, $inventory->getHeldItemIndex());
			self::assertTrue($player->isUsingItem());
			self::assertItem($old, $inventory->getItem(1));
			self::assertItem($active, $inventory->getItemInHand());
		}
		$consume = ReleaseItemTransactionData::new([], ReleaseItemTransactionData::ACTION_CONSUME, 3, self::wrapItem($active), Vector3::zero(), HandSlot::MAINHAND);
		self::assertTrue($handler->handleInventoryTransaction(InventoryTransactionPacket::create(0, null, $consume)));
		self::assertFalse($player->isUsingItem());
		self::assertItem(VanillaItems::GLASS_BOTTLE(), $inventory->getItemInHand());
	}

	public function testStaleConsumeDoesNotConsumeReplacementInSameSlot() : void{
		foreach([Hand::MAINHAND, Hand::OFFHAND] as $hand){
			$offHand = $hand === Hand::OFFHAND;
			$player = $this->player(GameMode::SURVIVAL, $offHand);
			$inventory = $hand->getInventory($player);
			$handler = $this->handler($player);
			$handSlot = $offHand ? HandSlot::OFFHAND : HandSlot::MAINHAND;
			$hotbarSlot = $offHand ? -1 : 3;
			$active = VanillaItems::POTION()->setCustomName("Active");

			foreach([VanillaItems::MILK_BUCKET(), VanillaItems::POTION()->setCustomName("Previous")] as $old){
				$inventory->setItemInHand($old);
				self::assertTrue($player->withInteractionHand($hand, $player->useHeldItem(...)));
				$late = ReleaseItemTransactionData::new([], ReleaseItemTransactionData::ACTION_CONSUME, $hotbarSlot, self::wrapItem($old), Vector3::zero(), $handSlot);
				$player->setUsingItem(false);
				$inventory->setItemInHand($active);
				self::assertTrue($player->withInteractionHand($hand, $player->useHeldItem(...)));

				self::assertTrue($handler->handleInventoryTransaction(InventoryTransactionPacket::create(0, null, $late)));
				self::assertItem($active, $inventory->getItemInHand());
				self::assertTrue($player->isUsingItem());
				self::assertSame($hand, $player->getUsingItemHand());
				self::assertSame(3, $player->getInventory()->getHeldItemIndex());
			}

			$consume = ReleaseItemTransactionData::new([], ReleaseItemTransactionData::ACTION_CONSUME, $hotbarSlot, self::wrapItem($active), Vector3::zero(), $handSlot);
			self::assertTrue($handler->handleInventoryTransaction(InventoryTransactionPacket::create(0, null, $consume)));
			self::assertFalse($player->isUsingItem());
			self::assertItem(VanillaItems::GLASS_BOTTLE(), $inventory->getItemInHand());
		}
	}

	public function testInteractionWithMissingEntityKeepsSelectedSlotAndItemUse() : void{
		$world = self::createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("getEntity")->willReturn(null);
		$player = $this->player(GameMode::SURVIVAL, false, $world);
		$inventory = $player->getInventory();
		$inventory->setItemInHand($potion = VanillaItems::POTION());
		$inventory->setItem(2, $sword = VanillaItems::DIAMOND_SWORD());
		self::assertTrue($player->useHeldItem());

		$interaction = UseItemOnEntityTransactionData::new(
			[], 1234, UseItemOnEntityTransactionData::ACTION_INTERACT, 2, HandSlot::MAINHAND,
			self::wrapItem($sword), Vector3::zero(), Vector3::zero()
		);
		self::assertFalse($this->handler($player)->handleInventoryTransaction(InventoryTransactionPacket::create(0, null, $interaction)));
		self::assertSame(3, $inventory->getHeldItemIndex());
		self::assertItem($potion, $inventory->getItemInHand());
		self::assertTrue($player->isUsingItem());
	}

	public function testStaleConsumeResyncsHungerWithoutUsingTheOtherHand() : void{
		$player = $this->player(GameMode::SURVIVAL);
		$player->getInventory()->setItemInHand($main = VanillaItems::POTION());
		$player->getOffHandInventory()->setItemInHand($off = VanillaItems::APPLE());
		self::assertTrue($player->useHeldItem());
		$hunger = $player->getAttributeMap()->get(Attribute::HUNGER);
		self::assertNotNull($hunger);
		$hunger->markSynchronized();
		$release = ReleaseItemTransactionData::new([], ReleaseItemTransactionData::ACTION_CONSUME, -1, ItemStackWrapper::legacy(ItemStack::null()), Vector3::zero(), HandSlot::OFFHAND);
		self::assertTrue($this->handler($player)->handleInventoryTransaction(InventoryTransactionPacket::create(0, null, $release)));
		self::assertTrue($hunger->isDesynchronized());
		self::assertTrue($player->isUsingItem());
		self::assertSame(Hand::MAINHAND, $player->getUsingItemHand());
		self::assertItem($main, $player->getInventory()->getItemInHand());
		self::assertItem($off, $player->getOffHandInventory()->getItemInHand());
	}

	public function testDisabledParityKeepsOrdinaryOffHandRules() : void{
		$player = $this->player(GameMode::SURVIVAL, false);
		$player->getInventory()->setItemInHand($main = VanillaItems::APPLE());
		$player->getOffHandInventory()->setItemInHand($off = VanillaItems::DIAMOND_HELMET());
		self::assertFalse($player->swapOffHand());
		self::assertTrue($this->handler($player)->handleInventoryTransaction(InventoryTransactionPacket::create(1, null, self::click(HandSlot::OFFHAND))));
		self::assertItem($main, $player->getInventory()->getItemInHand());
		self::assertItem($off, $player->getOffHandInventory()->getItemInHand());
		self::assertTrue($player->getArmorInventory()->getHelmet()->isNull());
		$player->getInventory()->setItemInHand($totem = VanillaItems::TOTEM());
		self::assertTrue($player->swapOffHand());
		self::assertItem($totem, $player->getOffHandInventory()->getItemInHand());
	}

	public function testDisabledParityAllowsTakingPartOfAnExistingOffHandStack() : void{
		$player = $this->player(GameMode::SURVIVAL, false);
		$inventory = $player->getInventory();
		$offHand = $player->getOffHandInventory();
		$fullStack = VanillaItems::APPLE()->setCount(16);
		$halfStack = VanillaItems::APPLE()->setCount(8);
		$empty = VanillaItems::AIR();
		$offHand->setItemInHand($fullStack);

		(new InventoryTransaction($player, [
			new SlotChangeAction($offHand, 0, $fullStack, $halfStack),
			new SlotChangeAction($inventory, 2, $empty, $halfStack)
		]))->execute();
		self::assertItem($halfStack, $offHand->getItemInHand());
		self::assertItem($halfStack, $inventory->getItem(2));

		$renamed = VanillaItems::APPLE()->setCount(4)->setCustomName("Replacement");
		$inventory->setItem(1, $renamed);
		foreach([
			[
				new SlotChangeAction($offHand, 0, $halfStack, $fullStack),
				new SlotChangeAction($inventory, 2, $halfStack, $empty)
			],
			[
				new SlotChangeAction($offHand, 0, $halfStack, $renamed),
				new SlotChangeAction($inventory, 1, $renamed, $halfStack)
			]
		] as $actions){
			try{
				(new InventoryTransaction($player, $actions))->execute();
				self::fail("A transaction adding an unsupported item to the off-hand should be rejected");
			}catch(TransactionValidationException){
				self::assertItem($halfStack, $offHand->getItemInHand());
				self::assertItem($halfStack, $inventory->getItem(2));
				self::assertItem($renamed, $inventory->getItem(1));
			}
		}
	}

	public function testCancelledSwapChangesNeitherHand() : void{
		$player = $this->player(GameMode::SURVIVAL);
		$player->getInventory()->setItemInHand($main = VanillaItems::APPLE());
		$player->getOffHandInventory()->setItemInHand($off = VanillaItems::BOW());
		$list = HandlerListManager::global()->getListFor(InventoryTransactionEvent::class);
		$listener = new RegisteredListener(static function(InventoryTransactionEvent $event) : void{
			$event->cancel();
		}, EventPriority::NORMAL, self::createStub(Plugin::class), false, new TimingsHandler("cancel swap"));
		$list->register($listener);
		try{
			self::assertFalse($player->swapOffHand());
			self::assertItem($main, $player->getInventory()->getItemInHand());
			self::assertItem($off, $player->getOffHandInventory()->getItemInHand());
		}finally{
			$list->unregister($listener);
		}
	}

	public function testConsumeFromAuthInputAndReturnBottleToOffHand() : void{
		$player = $this->player(GameMode::SURVIVAL);
		$player->getInventory()->setItemInHand($main = VanillaItems::DIAMOND_SWORD());
		$player->getOffHandInventory()->setItemInHand(VanillaItems::POTION());
		$handler = $this->handler($player);
		self::assertTrue($handler->handlePlayerAuthInput(self::input(self::click(HandSlot::OFFHAND))));
		self::assertSame(Hand::OFFHAND, $player->getUsingItemHand());
		self::assertSame(Hand::MAINHAND, $player->getInteractionHand());
		$release = ReleaseItemTransactionData::new([], ReleaseItemTransactionData::ACTION_RELEASE, 0, ItemStackWrapper::legacy(ItemStack::null()), Vector3::zero(), HandSlot::MAINHAND);
		self::assertTrue($handler->handleInventoryTransaction(InventoryTransactionPacket::create(2, null, $release)));
		self::assertTrue($player->isUsingItem());
		self::assertTrue($handler->handleInventoryTransaction(InventoryTransactionPacket::create(3, null, self::click(HandSlot::OFFHAND))));
		self::assertFalse($player->isUsingItem());
		self::assertItem($main, $player->getInventory()->getItemInHand());
		self::assertSame(3, $player->getInventory()->getHeldItemIndex());
		self::assertItem(VanillaItems::GLASS_BOTTLE(), $player->getOffHandInventory()->getItemInHand());
	}

	public function testIceBallLaunchFromOtherHandAndCancellation() : void{
		$world = $this->createMock(World::class);
		$world->method("isLoaded")->willReturn(true);
		$player = $this->player(GameMode::SURVIVAL, world: $world);
		$world->method("getServer")->willReturn($player->getServer());
		$world->expects(self::once())->method("addSound")->with(self::anything(), self::isInstanceOf(IceBallThrowSound::class));
		$player->getOffHandInventory()->setItemInHand(VanillaItems::ICE_BALL()->setCount(2));
		$handler = $this->handler($player);
		$projectiles = [];
		$list = HandlerListManager::global()->getListFor(ProjectileLaunchEvent::class);
		$listener = new RegisteredListener(static function(ProjectileLaunchEvent $event) use (&$projectiles) : void{
			$entity = $event->getEntity();
			self::assertInstanceOf(IceBall::class, $entity);
			if($projectiles !== []){
				$event->cancel();
			}
			$projectiles[] = $entity;
		}, EventPriority::NORMAL, self::createStub(Plugin::class), false, new TimingsHandler("ice ball"));
		$list->register($listener);
		try{
			foreach([1, 2] as $request){
				self::assertTrue($handler->handleInventoryTransaction(InventoryTransactionPacket::create($request, null, self::click(HandSlot::OFFHAND))));
				self::assertItem(VanillaItems::ICE_BALL(), $player->getOffHandInventory()->getItemInHand());
			}
			self::assertCount(2, $projectiles);
			$ball = $projectiles[0];
			self::assertSame($player->getId(), $ball->getOwningEntityId());
			self::assertSame(1.5, $ball->getMotion()->length());
			foreach([[0.25, 1], [0.5, 1], [0.8, 2], [1.5, 2], [2.0, 3]] as [$speed, $damage]){
				$ball->setMotion(new Vector3(0, 0, $speed));
				self::assertSame($damage, $ball->getResultDamage());
			}
		}finally{
			$list->unregister($listener);
			foreach($projectiles as $entity){
				$entity->close();
			}
		}
	}

	public function testRodDoesNotReelFromTheAirUseFollowingABlockClick() : void{
		Timings::init();
		$world = $this->createMock(World::class);
		$world->method("isLoaded")->willReturn(true);
		$player = $this->player(GameMode::SURVIVAL, world: $world);
		$world->method("getServer")->willReturn($player->getServer());
		$world->expects(self::once())->method("useItemOn")->willReturnCallback(static function(Vector3 $pos, FishingRod $rod) use ($player) : bool{
			$returned = [];
			return $rod->onInteractBlock($player, VanillaBlocks::AIR(), VanillaBlocks::STONE(), Facing::UP, Vector3::zero(), $returned) === \pocketmine\item\ItemUseResult::SUCCESS;
		});
		$player->getInventory()->setItemInHand(VanillaItems::FISHING_ROD());
		$handler = $this->handler($player);
		$click = self::click(HandSlot::MAINHAND, UseItemTransactionData::ACTION_CLICK_BLOCK);
		self::assertTrue($handler->handleInventoryTransaction(InventoryTransactionPacket::create(1, null, $click)));
		$hook = FishingRod::getFishingHook($player);
		self::assertNotNull($hook);
		try{
			for($this->tick = 0; $this->tick < 10; ++$this->tick){
				self::assertTrue($handler->handleInventoryTransaction(InventoryTransactionPacket::create(2, null, self::click(HandSlot::MAINHAND))));
				self::assertSame($hook, FishingRod::getFishingHook($player));
			}
			self::assertTrue($handler->handleInventoryTransaction(InventoryTransactionPacket::create(2, null, self::click(HandSlot::MAINHAND))));
			self::assertNull(FishingRod::getFishingHook($player));
		}finally{
			$hook->close();
		}
	}

	public function testCreativeBlankMapsConvertOncePerUseAcrossBothInputPaths() : void{
		Timings::init();
		$path = sys_get_temp_dir() . "/pm-map-input-" . bin2hex(random_bytes(6)) . "/";
		mkdir($path);
		try{
			$world = self::createStub(World::class);
			$world->method("isLoaded")->willReturn(true);
			$world->method("getFolderName")->willReturn("world");
			$world->method("getDimension")->willReturn(Dimension::OVERWORLD);
			$player = $this->player(GameMode::CREATIVE, world: $world, dataPath: $path);
			$player->getInventory()->setItemInHand(VanillaItems::EMPTY_MAP()->setCount(2));
			$handler = $this->handler($player);
			$air = self::click(HandSlot::MAINHAND);
			$block = self::click(HandSlot::MAINHAND, UseItemTransactionData::ACTION_CLICK_BLOCK);
			self::assertTrue($handler->handleInventoryTransaction(InventoryTransactionPacket::create(1, null, $air)));
			self::assertItem(VanillaItems::EMPTY_MAP(), $player->getInventory()->getItemInHand());
			for($this->tick = 0; $this->tick < 10; ++$this->tick){
				self::assertTrue($handler->handleInventoryTransaction(InventoryTransactionPacket::create(2, null, $block)));
				self::assertTrue($handler->handleInventoryTransaction(InventoryTransactionPacket::create(3, null, $air)));
			}
			$repeat = self::click(HandSlot::MAINHAND, trigger: TriggerType::SIMULATION_TICK);
			self::assertTrue($handler->handleInventoryTransaction(InventoryTransactionPacket::create(3, null, $repeat)));
			$files = glob($path . "maps/*.nbt");
			self::assertIsArray($files);
			self::assertCount(1, $files);
			self::assertTrue($handler->handleInventoryTransaction(InventoryTransactionPacket::create(4, null, $air)));
			$map = $player->getInventory()->getItemInHand();
			self::assertInstanceOf(FilledMap::class, $map);
			self::assertSame(2, $map->getNamedTag()->getInt("map_name_index"));
			$files = glob($path . "maps/*.nbt");
			self::assertIsArray($files);
			self::assertCount(2, $files);
			$converter = TypeConverter::getInstance();
			self::assertItem($map, $converter->netItemStackToCore($converter->coreItemStackToNet($map)));
		}finally{
			(new Filesystem())->remove($path);
		}
	}

	public function testBlockInteractionCanFallThroughToOtherHand() : void{
		Timings::init();
		$world = $this->createMock(World::class);
		$world->method("isLoaded")->willReturn(true);
		$player = $this->player(GameMode::SURVIVAL, true, $world);
		$player->getInventory()->setItemInHand($main = VanillaItems::DIAMOND_SWORD());
		$player->getOffHandInventory()->setItemInHand($off = VanillaItems::APPLE()->setCount(3));
		$world->expects(self::exactly(2))->method("useItemOn")->willReturnCallback(static function(Vector3 $pos, Item $item) use ($player, $off) : bool{
			if($player->getInteractionHand() === Hand::MAINHAND){
				return false;
			}
			self::assertItem($off, $item);
			$item->pop();
			return true;
		});
		$handler = $this->handler($player);
		$first = self::click(HandSlot::MAINHAND, UseItemTransactionData::ACTION_CLICK_BLOCK);
		$second = self::click(HandSlot::OFFHAND, UseItemTransactionData::ACTION_CLICK_BLOCK, PredictedResult::SUCCESS);
		self::assertTrue($handler->handleInventoryTransaction(InventoryTransactionPacket::create(1, null, $first)));
		self::assertTrue($handler->handleInventoryTransaction(InventoryTransactionPacket::create(2, null, $second)));
		self::assertItem($main, $player->getInventory()->getItemInHand());
		self::assertItem($off->setCount(2), $player->getOffHandInventory()->getItemInHand());
	}

	public function testClientFallbackDoesNotRepeatSuccessfulServerInteraction() : void{
		Timings::init();
		$world = $this->createMock(World::class);
		$world->method("isLoaded")->willReturn(true);
		$player = $this->player(GameMode::SURVIVAL, world: $world);
		$player->getOffHandInventory()->setItemInHand($off = VanillaBlocks::STONE()->asItem());
		$world->expects(self::once())->method("useItemOn")->willReturn(true);
		$handler = $this->handler($player);
		$first = self::click(HandSlot::MAINHAND, UseItemTransactionData::ACTION_CLICK_BLOCK);
		$second = self::click(HandSlot::OFFHAND, UseItemTransactionData::ACTION_CLICK_BLOCK, PredictedResult::SUCCESS);
		self::assertTrue($handler->handleInventoryTransaction(InventoryTransactionPacket::create(1, null, $first)));
		self::assertTrue($handler->handleInventoryTransaction(InventoryTransactionPacket::create(2, null, $second)));
		self::assertItem($off, $player->getOffHandInventory()->getItemInHand());
	}

	public function testPlayerArmSwingEncodesBothHands() : void{
		self::assertArmSwingHands($this->player(GameMode::SURVIVAL));
	}

	public function testHumanNpcArmSwingEncodesBothHands() : void{
		$npc = self::createStub(Human::class);
		(new \ReflectionProperty(Entity::class, "closed"))->setValue($npc, true);
		$npc->method("getId")->willReturn(1234);
		self::assertArmSwingHands($npc);
	}

	private static function assertArmSwingHands(Human $human) : void{
		foreach([
			[new ArmSwingAnimation($human), HandSlot::MAINHAND],
			[new ArmSwingAnimation($human, Hand::OFFHAND), HandSlot::OFFHAND]
		] as [$animation, $hand]){
			$packets = $animation->encode();
			self::assertCount(1, $packets);
			self::assertInstanceOf(AnimatePacket::class, $packets[0]);
			$writer = new ByteBufferWriter();
			$packets[0]->encode($writer);
			$reader = new ByteBufferReader($writer->getData());
			$packet = new AnimatePacket();
			$packet->decode($reader);
			self::assertSame(0, $reader->getUnreadLength());
			self::assertSame(AnimatePacket::ACTION_SWING_ARM, $packet->action);
			self::assertSame($human->getId(), $packet->actorRuntimeId);
			self::assertSame($hand, $packet->hand);
		}
	}

	public function testMobArmSwingEncodesActorEvent() : void{
		$mob = self::createStub(Living::class);
		(new \ReflectionProperty(Entity::class, "closed"))->setValue($mob, true);
		$mob->method("getId")->willReturn(42);

		$packets = (new ArmSwingAnimation($mob))->encode();
		self::assertCount(1, $packets);
		$packet = $packets[0];
		self::assertInstanceOf(ActorEventPacket::class, $packet);
		self::assertSame(ActorEvent::ARM_SWING, $packet->eventId);
		self::assertSame($mob->getId(), $packet->actorRuntimeId);
	}
}
