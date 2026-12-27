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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use pocketmine\block\VanillaBlocks;
use pocketmine\data\bedrock\PotionTypeIdMap;
use pocketmine\entity\effect\EffectManager;
use pocketmine\entity\effect\VanillaEffects;
use pocketmine\entity\projectile\Arrow;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\event\entity\EntityItemPickupEvent;
use pocketmine\event\entity\EntityRegainHealthEvent;
use pocketmine\event\entity\ProjectileLaunchEvent;
use pocketmine\event\EventPriority;
use pocketmine\event\HandlerListManager;
use pocketmine\event\RegisteredListener;
use pocketmine\inventory\Hand;
use pocketmine\inventory\PlayerInventory;
use pocketmine\inventory\PlayerOffHandInventory;
use pocketmine\item\enchantment\EnchantmentInstance;
use pocketmine\item\enchantment\VanillaEnchantments;
use pocketmine\item\ItemUseResult;
use pocketmine\item\PotionType;
use pocketmine\item\VanillaItems;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;
use pocketmine\math\RayTraceResult;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\BedrockExperiments;
use pocketmine\network\mcpe\protocol\types\entity\ByteMetadataProperty;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataCollection;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use pocketmine\network\mcpe\protocol\types\entity\ShortMetadataProperty;
use pocketmine\player\Player;
use pocketmine\PlayerStubTrait;
use pocketmine\plugin\Plugin;
use pocketmine\Server;
use pocketmine\timings\Timings;
use pocketmine\timings\TimingsHandler;
use pocketmine\world\World;
use Ramsey\Uuid\Uuid;
use function intdiv;

final class TippedArrowTest extends TestCase{
	use PlayerStubTrait;

	private World $world;
	private Location $origin;
	private Player $player;
	private PlayerInventory $inventory;
	private PlayerOffHandInventory $offHand;

	/** @var list<Arrow> */
	private array $arrows = [];

	protected function setUp() : void{
		Timings::init();
		$world = self::createStub(World::class);
		$server = self::createStub(Server::class);
		$server->method("getExperiments")->willReturn(new BedrockExperiments(["offhand_parity" => true], self::createStub(\Logger::class)));
		$world->method("getServer")->willReturn($server);
		$world->method("isLoaded")->willReturn(true);
		$world->method("getBlock")->willReturn(VanillaBlocks::AIR());
		$world->method("addEntity")->willReturnCallback(function(Entity $entity) : void{
			if($entity instanceof Arrow){
				$this->arrows[] = $entity;
			}
		});
		$this->world = $world;
		$this->origin = new Location(0, 64, 0, $world, 0, 0);

		$player = self::createPlayerStub();
		$player->method("getServer")->willReturn($server);
		$player->method("getInteractionHand")->willReturn(Hand::MAINHAND);
		$player->method("getId")->willReturn(42);
		$player->method("getUniqueId")->willReturn(Uuid::fromString("f2b8aeb0-a9b4-40df-af56-d1002d9be731"));
		$player->method("getItemUseDuration")->willReturn(20);
		$player->method("getLocation")->willReturn($this->origin);
		$player->method("getDirectionVector")->willReturn(new Vector3(0, 0, 1));
		$player->method("getWorld")->willReturn($world);
		$player->method("getEyePos")->willReturn($this->origin->add(0, 1.62, 0));
		$player->method("hasFiniteResources")->willReturn(true);
		$this->inventory = new PlayerInventory($player);
		$this->offHand = new PlayerOffHandInventory($player);
		$player->method("getInventory")->willReturn($this->inventory);
		$player->method("getOffHandInventory")->willReturn($this->offHand);
		(new \ReflectionProperty(Entity::class, "closed"))->setValue($player, false);
		$this->player = $player;
	}

	protected function tearDown() : void{
		foreach($this->arrows as $arrow){
			$arrow->close();
		}
		(new \ReflectionProperty(Entity::class, "closed"))->setValue($this->player, true);
	}

	public function testOffHandTippedArrowsTakePriorityAndAreConsumedDespiteInfinity() : void{
		$bow = VanillaItems::BOW();
		$bow->addEnchantment(new EnchantmentInstance(VanillaEnchantments::INFINITY()));
		$this->inventory->setItem(0, VanillaItems::ARROW()->setCount(3));
		$tipped = VanillaItems::ARROW()->setPotionType(PotionType::POISON);
		$this->offHand->setItem(0, (clone $tipped)->setCount(2));
		$returnedItems = [];

		self::assertTrue($bow->canStartUsingItem($this->player));
		self::assertSame(ItemUseResult::SUCCESS, $bow->onReleaseUsing($this->player, $returnedItems));
		self::assertCount(1, $this->arrows);
		self::assertSame(PotionType::POISON, $this->arrows[0]->getPotionType());
		self::assertSame(Arrow::PICKUP_ANY, $this->arrows[0]->getPickupMode());
		self::assertTrue($this->offHand->getItem(0)->equalsExact($tipped));
		self::assertSame(3, $this->inventory->getItem(0)->getCount());
		self::assertSame(1, $bow->getDamage());
	}

	public function testInfinityPreservesPlainArrowsAndDisablesSurvivalPickup() : void{
		$bow = VanillaItems::BOW();
		$bow->addEnchantment(new EnchantmentInstance(VanillaEnchantments::INFINITY()));
		$this->inventory->setItem(8, VanillaItems::ARROW());
		$returnedItems = [];

		self::assertSame(ItemUseResult::SUCCESS, $bow->onReleaseUsing($this->player, $returnedItems));
		self::assertCount(1, $this->arrows);
		self::assertSame(Arrow::PICKUP_CREATIVE, $this->arrows[0]->getPickupMode());
		self::assertNull($this->arrows[0]->getPotionType());
		self::assertTrue($this->inventory->getItem(8)->equalsExact(VanillaItems::ARROW()));
		self::assertSame(1, $bow->getDamage());
	}

	public function testLaunchCancellationKeepsTheOriginalAmmoAndDurability() : void{
		$bow = VanillaItems::BOW();
		$tipped = VanillaItems::ARROW()->setPotionType(PotionType::POISON);
		$this->offHand->setItem(0, $tipped);
		$returnedItems = [];
		$list = HandlerListManager::global()->getListFor(ProjectileLaunchEvent::class);
		$listener = new RegisteredListener(static function(ProjectileLaunchEvent $event) : void{
			$event->cancel();
		}, EventPriority::NORMAL, self::createStub(Plugin::class), false, new TimingsHandler("test"));
		$list->register($listener);
		try{
			self::assertSame(ItemUseResult::FAIL, $bow->onReleaseUsing($this->player, $returnedItems));
			self::assertCount(1, $this->arrows);
			self::assertTrue($this->arrows[0]->isFlaggedForDespawn());
			self::assertTrue($this->offHand->getItem(0)->equalsExact($tipped));
			self::assertSame(0, $bow->getDamage());
		}finally{
			$list->unregister($listener);
		}
	}

	public function testLaunchListenerCanAddMatchingAmmoWithoutLosingIt() : void{
		$ammo = VanillaItems::ARROW()->setPotionType(PotionType::POISON);
		$this->offHand->setItem(0, $ammo);
		$returnedItems = [];
		$list = HandlerListManager::global()->getListFor(ProjectileLaunchEvent::class);
		$listener = new RegisteredListener(function(ProjectileLaunchEvent $event) use ($ammo) : void{
			$this->offHand->addItem($ammo);
		}, EventPriority::NORMAL, self::createStub(Plugin::class), false, new TimingsHandler("test"));
		$list->register($listener);
		try{
			self::assertSame(ItemUseResult::SUCCESS, VanillaItems::BOW()->onReleaseUsing($this->player, $returnedItems));
			self::assertTrue($this->offHand->getItem(0)->equalsExact($ammo));
			self::assertSame(PotionType::POISON, $this->arrows[0]->getPotionType());
		}finally{
			$list->unregister($listener);
		}
	}

	public function testRemovingAmmoInTheLaunchEventAbortsTheShot() : void{
		$bow = VanillaItems::BOW();
		$this->offHand->setItem(0, VanillaItems::ARROW()->setPotionType(PotionType::POISON));
		$returnedItems = [];
		$list = HandlerListManager::global()->getListFor(ProjectileLaunchEvent::class);
		$listener = new RegisteredListener(function(ProjectileLaunchEvent $event) : void{
			$this->offHand->setItem(0, VanillaItems::ARROW()->setPotionType(PotionType::SLOWNESS));
		}, EventPriority::NORMAL, self::createStub(Plugin::class), false, new TimingsHandler("test"));
		$list->register($listener);
		try{
			self::assertSame(ItemUseResult::FAIL, $bow->onReleaseUsing($this->player, $returnedItems));
			self::assertCount(1, $this->arrows);
			self::assertTrue($this->arrows[0]->isFlaggedForDespawn());
			self::assertTrue($this->offHand->getItem(0)->equalsExact(VanillaItems::ARROW()->setPotionType(PotionType::SLOWNESS)));
			self::assertSame(0, $bow->getDamage());
		}finally{
			$list->unregister($listener);
		}
	}

	public function testArrowDisplayTracksPotionAndResetsWhenCleared() : void{
		$arrow = new Arrow($this->origin, null, false);
		$properties = new EntityMetadataCollection();
		$sync = new \ReflectionMethod(Arrow::class, "syncNetworkData");
		$arrow->setPotionType(PotionType::POISON);
		$sync->invoke($arrow, $properties);
		$id = PotionTypeIdMap::getInstance()->toId(PotionType::POISON);
		self::assertEquals(new ShortMetadataProperty($id), $properties->getAll()[EntityMetadataProperties::POTION_AUX_VALUE]);
		self::assertEquals(new ByteMetadataProperty($id + 1), $properties->getAll()[EntityMetadataProperties::MINECART_HAS_DISPLAY]);
		$arrow->setPotionType(null);
		$sync->invoke($arrow, $properties);
		self::assertEquals(new ByteMetadataProperty(0), $properties->getAll()[EntityMetadataProperties::MINECART_HAS_DISPLAY]);
	}

	public function testPotionTypeSurvivesSavingAndLoading() : void{
		$arrow = new Arrow($this->origin, null, false);
		$arrow->setPotionType(PotionType::LONG_POISON);
		$nbt = $arrow->saveNBT();
		self::assertSame(PotionTypeIdMap::getInstance()->toId(PotionType::LONG_POISON) + 1, $nbt->getShort("auxValue"));

		$loaded = new Arrow($this->origin, null, false, $nbt);
		self::assertSame(PotionType::LONG_POISON, $loaded->getPotionType());

		$loaded->setPotionType(null);
		$plain = new Arrow($this->origin, null, false, $loaded->saveNBT());
		self::assertNull($plain->getPotionType());
		$nbt->removeTag("PotionId");
		$legacy = new Arrow($this->origin, null, false, $nbt);
		self::assertSame(PotionType::LONG_POISON, $legacy->getPotionType());
		$unknown = new Arrow($this->origin, null, false, $nbt->setShort("auxValue", 32767));
		self::assertNull($unknown->getPotionType());
	}

	public function testNamedTippedArrowKeepsItsItemDataThroughShootSaveAndPickup() : void{
		$ammo = VanillaItems::ARROW()
			->setPotionType(PotionType::POISON)
			->setCustomName("Marked arrow")
			->setLore(["Item data survives pickup"]);
		$ammo->getNamedTag()->setString("testPluginData", "marker");
		$this->offHand->setItem(0, (clone $ammo)->setCount(2));
		$returnedItems = [];

		self::assertSame(ItemUseResult::SUCCESS, VanillaItems::BOW()->onReleaseUsing($this->player, $returnedItems));
		self::assertTrue($this->offHand->getItem(0)->equalsExact($ammo));
		$arrow = $this->arrows[0];
		$target = VanillaBlocks::STONE();
		$target->position($this->world, 0, 64, 1);
		(new \ReflectionMethod(Arrow::class, "onHitBlock"))->invoke($arrow, $target, $this->getHitResult());
		$loaded = new Arrow($this->origin, null, false, $arrow->saveNBT());
		self::assertSame(PotionType::POISON, $loaded->getPotionType());
		$loaded->onCollideWithPlayer($this->player);
		self::assertTrue($loaded->isFlaggedForDespawn());
		self::assertTrue($this->offHand->getItem(0)->equalsExact($ammo->setCount(2)));
	}

	/** @return iterable<string, array{bool}> */
	public static function damageAcceptance() : iterable{
		yield "damage accepted" => [true];
		yield "damage cancelled" => [false];
	}

	#[DataProvider("damageAcceptance")]
	public function testPoisonFollowsTheProjectileDamageDecision(bool $accepted) : void{
		$arrow = new Arrow($this->origin, null, false);
		$arrow->setPotionType(PotionType::LONG_POISON);
		$arrow->setMotion(new Vector3(0, 0, 3));
		$target = $this->createTarget();
		$target->method("isAlive")->willReturn(true);
		$effects = new EffectManager($target);
		$target->method("getEffects")->willReturn($effects);
		$target->expects(self::once())->method("attack")->willReturnCallback(static function(EntityDamageEvent $event) use ($accepted) : void{
			self::assertSame(EntityDamageEvent::CAUSE_PROJECTILE, $event->getCause());
			if(!$accepted){
				$event->cancel();
			}
		});

		(new \ReflectionMethod(Arrow::class, "onHitEntity"))->invoke($arrow, $target, $this->getHitResult());
		$poison = $effects->get(VanillaEffects::POISON());
		if($accepted){
			self::assertNotNull($poison);
			self::assertSame(intdiv(2400, 8), $poison->getDuration());
		}else{
			self::assertNull($poison);
		}
		self::assertTrue($arrow->isFlaggedForDespawn());
	}

	public function testInstantEffectsApplyWithoutEnteringTheEffectCollection() : void{
		$arrow = new Arrow($this->origin, null, false);
		$arrow->setPotionType(PotionType::HEALING);
		$arrow->setMotion(new Vector3(0, 0, 3));
		$target = $this->createTarget();
		$target->method("isAlive")->willReturn(true);
		$target->method("getHealth")->willReturn(10.0);
		$target->method("getMaxHealth")->willReturn(20);
		$target->expects(self::never())->method("getEffects");
		$target->expects(self::once())->method("heal")->willReturnCallback(static function(EntityRegainHealthEvent $event) : void{
			self::assertSame(4.0, $event->getAmount());
			self::assertSame(EntityRegainHealthEvent::CAUSE_MAGIC, $event->getRegainReason());
		});

		(new \ReflectionMethod(Arrow::class, "onHitEntity"))->invoke($arrow, $target, $this->getHitResult());
	}

	public function testPickupRestoresOnlyTheMatchingTippedArrowAndRespectsCancellation() : void{
		$arrow = new Arrow($this->origin, null, false);
		$arrow->setPotionType(PotionType::POISON);
		$tipped = VanillaItems::ARROW()->setPotionType(PotionType::POISON);
		$this->offHand->setItem(0, $tipped);
		$this->inventory->setItem(0, VanillaItems::ARROW());
		$target = VanillaBlocks::STONE();
		$target->position($this->world, 0, 64, 1);
		(new \ReflectionMethod(Arrow::class, "onHitBlock"))->invoke($arrow, $target, $this->getHitResult());

		$list = HandlerListManager::global()->getListFor(EntityItemPickupEvent::class);
		$attempts = 0;
		$listener = new RegisteredListener(function(EntityItemPickupEvent $event) use ($tipped, $arrow, &$attempts) : void{
			self::assertSame(1, ++$attempts);
			$arrow->onCollideWithPlayer($this->player);
			self::assertTrue($event->getItem()->equalsExact($tipped));
			$event->cancel();
		}, EventPriority::NORMAL, self::createStub(Plugin::class), false, new TimingsHandler("test"));
		$list->register($listener);
		try{
			$arrow->onCollideWithPlayer($this->player);
			self::assertFalse($arrow->isFlaggedForDespawn());
			self::assertSame(1, $this->offHand->getItem(0)->getCount());
		}finally{
			$list->unregister($listener);
		}

		$arrow->onCollideWithPlayer($this->player);
		self::assertTrue($arrow->isFlaggedForDespawn());
		$arrow->onCollideWithPlayer($this->player);
		self::assertTrue($this->offHand->getItem(0)->equalsExact($tipped->setCount(2)));
		self::assertTrue($this->inventory->getItem(0)->equalsExact(VanillaItems::ARROW()));
	}

	private function createTarget() : Living&MockObject{
		return $this->getMockBuilder(Villager::class)
			->disableOriginalConstructor()
			->onlyMethods(["isAlive", "getEffects", "attack", "getHealth", "getMaxHealth", "isUndead", "heal", "onDispose"])
			->getMock();
	}

	private function getHitResult() : RayTraceResult{
		return new RayTraceResult(AxisAlignedBB::one()->offset(0, 64, 1), Facing::NORTH, new Vector3(0.5, 64.5, 1));
	}
}
