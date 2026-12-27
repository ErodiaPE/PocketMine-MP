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

namespace pocketmine\item;

use PHPUnit\Framework\TestCase;
use pocketmine\block\VanillaBlocks;
use pocketmine\entity\Entity;
use pocketmine\entity\Human;
use pocketmine\entity\Location;
use pocketmine\entity\projectile\Arrow as ArrowEntity;
use pocketmine\entity\projectile\CrossbowFirework;
use pocketmine\entity\Zombie;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\event\entity\EntityShootBowEvent;
use pocketmine\event\entity\ProjectileLaunchEvent;
use pocketmine\event\EventPriority;
use pocketmine\event\HandlerListManager;
use pocketmine\event\RegisteredListener;
use pocketmine\inventory\CallbackInventoryListener;
use pocketmine\inventory\Hand;
use pocketmine\inventory\PlayerInventory;
use pocketmine\inventory\PlayerOffHandInventory;
use pocketmine\item\enchantment\EnchantmentInstance;
use pocketmine\item\enchantment\ItemEnchantmentTags;
use pocketmine\item\enchantment\VanillaEnchantments;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\BedrockExperiments;
use pocketmine\network\mcpe\NetworkSession;
use pocketmine\player\GameMode;
use pocketmine\player\Player;
use pocketmine\plugin\Plugin;
use pocketmine\Server;
use pocketmine\timings\TimingsHandler;
use pocketmine\world\World;
use Ramsey\Uuid\Uuid;
use function array_values;

final class CrossbowTest extends TestCase{
	private World $world;
	private ?Player $player = null;
	private GameMode $gameMode = GameMode::SURVIVAL;

	protected function setUp() : void{
		$world = self::createStub(World::class);
		$server = self::createStub(Server::class);
		$server->method("getExperiments")->willReturn(new BedrockExperiments(["offhand_parity" => true], self::createStub(\Logger::class)));
		$world->method("getServer")->willReturn($server);
		$world->method("isLoaded")->willReturn(true);
		$world->method("getBlockAt")->willReturn(VanillaBlocks::AIR());
		$this->world = $world;
	}

	protected function tearDown() : void{
		if($this->player !== null){
			(new \ReflectionProperty(Entity::class, "closed"))->setValue($this->player, true);
		}
	}

	private function player(int $useTicks, Hand $hand = Hand::MAINHAND) : Player{
		$player = self::createStub(Player::class);
		$player->method("getServer")->willReturn($this->world->getServer());
		$player->method("getInteractionHand")->willReturn($hand);
		$location = new Location(0, 64, 0, $this->world, 0, 0);
		$player->method("getLocation")->willReturn($location);
		$player->method("getWorld")->willReturn($this->world);
		$player->method("getPosition")->willReturn($location->asPosition());
		$player->method("getEyePos")->willReturn(new Vector3(0, 65.62, 0));
		$player->method("getDirectionVector")->willReturn(new Vector3(0, 0, 1));
		$player->method("getItemUseDuration")->willReturn($useTicks);
		$player->method("getGamemode")->willReturnCallback(fn() : GameMode => $this->gameMode);
		$player->method("hasFiniteResources")->willReturnCallback(fn() : bool => $this->gameMode !== GameMode::CREATIVE);
		$player->method("getUniqueId")->willReturn(Uuid::uuid4());
		$player->method("getInventory")->willReturn(new PlayerInventory($player));
		$player->method("getOffHandInventory")->willReturn(new PlayerOffHandInventory($player));
		$player->method("getNetworkSession")->willReturn(self::createStub(NetworkSession::class));
		(new \ReflectionProperty(Player::class, "logger"))->setValue($player, new \PrefixedLogger(self::createStub(\Logger::class), "crossbow test"));
		$this->player = $player;
		return $player;
	}

	public function testLoadedRocketPersistsAsSingleItem() : void{
		$rocket = VanillaItems::FIREWORK_ROCKET()->setFlightTimeMultiplier(3)->setCount(16);
		$crossbow = VanillaItems::CROSSBOW()->setChargedItem($rocket);
		self::assertContains(ItemEnchantmentTags::CROSSBOW, $crossbow->getEnchantmentTags());
		self::assertSame(16, $rocket->getCount());
		$parsed = Item::nbtDeserialize($crossbow->nbtSerialize());
		self::assertInstanceOf(Crossbow::class, $parsed);
		$loaded = $parsed->getChargedItem();
		self::assertInstanceOf(FireworkRocket::class, $loaded);
		self::assertSame(3, $loaded->getFlightTimeMultiplier());
		self::assertSame(1, $loaded->getCount());
		$loaded->setFlightTimeMultiplier(1);
		self::assertTrue($crossbow->equalsExact($parsed));
		self::assertNull($parsed->setChargedItem(null)->getNamedTag()->getTag(Crossbow::TAG_CHARGED_ITEM));
	}

	public function testNestedCrossbowIsIgnored() : void{
		$crossbow = VanillaItems::CROSSBOW()->setChargedItem(VanillaItems::ARROW());
		$crossbow->setNamedTag($crossbow->getNamedTag()->setTag(Crossbow::TAG_CHARGED_ITEM, $crossbow->nbtSerialize()));
		self::assertFalse($crossbow->isCharged());
	}

	public function testQuickChargeConsumesOffhandRocketAndMultishotDurabilityOnLoad() : void{
		$player = $this->player(10);
		$player->getOffHandInventory()->setItem(0, VanillaItems::FIREWORK_ROCKET()->setCount(2));
		$player->getInventory()->setItem(1, VanillaItems::ARROW()->setCount(3));
		$crossbow = VanillaItems::CROSSBOW();
		$returnedItems = [];

		self::assertSame(25, $crossbow->getChargeTimeTicks());
		self::assertSame(ItemUseResult::FAIL, $crossbow->onReleaseUsing($player, $returnedItems));
		self::assertSame(2, $player->getOffHandInventory()->getItem(0)->getCount());
		$crossbow->addEnchantment(new EnchantmentInstance(VanillaEnchantments::QUICK_CHARGE(), 3));
		$crossbow->addEnchantment(new EnchantmentInstance(VanillaEnchantments::MULTISHOT(), 1));

		self::assertSame(10, $crossbow->getChargeTimeTicks());
		self::assertSame(ItemUseResult::SUCCESS, $crossbow->onReleaseUsing($player, $returnedItems));
		self::assertInstanceOf(FireworkRocket::class, $crossbow->getChargedItem());
		self::assertSame(9, $crossbow->getDamage());
		self::assertSame(1, $player->getOffHandInventory()->getItem(0)->getCount());
		self::assertSame(3, $player->getInventory()->getItem(1)->getCount());

		$player->getInventory()->setItemInHand($crossbow);
		self::assertSame(ItemUseResult::SUCCESS, $crossbow->onClickAir($player, new Vector3(0, 0, 1), $returnedItems));
		$held = $player->getInventory()->getItemInHand();
		self::assertInstanceOf(Crossbow::class, $held);
		self::assertFalse($held->isCharged());
		self::assertSame(9, $held->getDamage());
		self::assertCount(3, $this->world->updateEntities);
		foreach($this->world->updateEntities as $rocket){
			self::assertInstanceOf(CrossbowFirework::class, $rocket);
		}
	}

	public function testInfinityOnlySavesPlainArrows() : void{
		$player = $this->player(25);
		$bow = VanillaItems::BOW();
		$bow->addEnchantment(new EnchantmentInstance(VanillaEnchantments::INFINITY(), 1));
		$player->getInventory()->setItemInHand($bow);
		$player->getInventory()->setItem(1, VanillaItems::ARROW());
		$player->getOffHandInventory()->setItem(0, VanillaItems::ARROW()->setPotionType(PotionType::SLOWNESS));
		$returnedItems = [];
		self::assertSame(ItemUseResult::SUCCESS, $bow->onReleaseUsing($player, $returnedItems));
		self::assertTrue($player->getOffHandInventory()->isSlotEmpty(0));
		self::assertSame(ItemUseResult::SUCCESS, $bow->onReleaseUsing($player, $returnedItems));
		self::assertSame(1, $player->getInventory()->getItem(1)->getCount());
		[$tipped, $normal] = array_values($this->world->updateEntities);
		self::assertInstanceOf(ArrowEntity::class, $tipped);
		self::assertInstanceOf(ArrowEntity::class, $normal);
		self::assertSame(PotionType::SLOWNESS, $tipped->getPotionType());
		self::assertSame(ArrowEntity::PICKUP_ANY, $tipped->getPickupMode());
		self::assertNull($normal->getPotionType());
		self::assertSame(ArrowEntity::PICKUP_CREATIVE, $normal->getPickupMode());
	}

	public function testMultishotArrowsSpreadAndOnlyTheCenterIsRecoverable() : void{
		$player = $this->player(25);
		$crossbow = VanillaItems::CROSSBOW();
		$crossbow->addEnchantment(new EnchantmentInstance(VanillaEnchantments::MULTISHOT(), 1));
		$player->getInventory()->setItem(1, VanillaItems::ARROW()->setPotionType(PotionType::SLOWNESS)->setCount(3));
		$returnedItems = [];
		self::assertSame(ItemUseResult::SUCCESS, $crossbow->onReleaseUsing($player, $returnedItems));
		self::assertSame(2, $player->getInventory()->getItem(1)->getCount());
		$crossbow = Item::nbtDeserialize($crossbow->nbtSerialize());
		self::assertInstanceOf(Crossbow::class, $crossbow);
		$player->getInventory()->setItemInHand($crossbow);
		self::assertSame(ItemUseResult::SUCCESS, $crossbow->onClickAir($player, new Vector3(0, 0, 1), $returnedItems));
		self::assertCount(3, $this->world->updateEntities);
		[$center, $left, $right] = array_values($this->world->updateEntities);
		self::assertInstanceOf(ArrowEntity::class, $center);
		self::assertInstanceOf(ArrowEntity::class, $left);
		self::assertInstanceOf(ArrowEntity::class, $right);
		foreach([$center, $left, $right] as $projectile){
			self::assertSame(PotionType::SLOWNESS, $projectile->getPotionType());
		}
		self::assertSame(ArrowEntity::PICKUP_ANY, $center->getPickupMode());
		self::assertSame(ArrowEntity::PICKUP_CREATIVE, $left->getPickupMode());
		self::assertSame(ArrowEntity::PICKUP_CREATIVE, $right->getPickupMode());
		self::assertEqualsWithDelta(0, $center->getMotion()->x, 0.00001);
		self::assertLessThan(0, $left->getMotion()->x);
		self::assertGreaterThan(0, $right->getMotion()->x);
		self::assertEqualsWithDelta($left->getMotion()->x, -$right->getMotion()->x, 0.00001);
	}

	public function testCustomArrowKeepsItsItemDataAfterPickup() : void{
		$player = $this->player(25);
		$ammo = VanillaItems::ARROW()->setCustomName("Marked arrow")->setLore(["Item data survives pickup"]);
		$ammo->getNamedTag()->setString("testPluginData", "marker");
		$crossbow = VanillaItems::CROSSBOW()->setChargedItem($ammo);
		$player->getInventory()->setItemInHand($crossbow);
		$returnedItems = [];
		self::assertSame(ItemUseResult::SUCCESS, $crossbow->onClickAir($player, new Vector3(0, 0, 1), $returnedItems));
		[$arrow] = array_values($this->world->updateEntities);
		self::assertInstanceOf(ArrowEntity::class, $arrow);
		$player->getInventory()->clearAll();
		(new \ReflectionProperty(ArrowEntity::class, "blockHit"))->setValue($arrow, new Vector3(0, 64, 1));
		$arrow->onCollideWithPlayer($player);
		self::assertTrue($player->getInventory()->getItem(0)->equalsExact($ammo));
	}

	public function testOffHandShotOnlyDischargesTheFiringCrossbow() : void{
		$player = $this->player(25, Hand::OFFHAND);
		$loaded = VanillaItems::CROSSBOW()->setChargedItem(VanillaItems::ARROW());
		$player->getInventory()->setItemInHand($loaded);
		$player->getOffHandInventory()->setItemInHand($loaded);
		$hands = [];
		$handler = static function(EntityShootBowEvent $event) use (&$hands) : void{
			$hands[] = $event->getHand();
		};
		$list = HandlerListManager::global()->getListFor(EntityShootBowEvent::class);
		$listener = new RegisteredListener($handler, EventPriority::NORMAL, self::createStub(Plugin::class), false, new TimingsHandler("off-hand crossbow test"));
		$list->register($listener);
		try{
			$returnedItems = [];
			self::assertSame(ItemUseResult::SUCCESS, $loaded->onClickAir($player, new Vector3(0, 0, 1), $returnedItems));
			self::assertSame([Hand::OFFHAND], $hands);
			self::assertTrue($loaded->equalsExact($player->getInventory()->getItemInHand()));
			self::assertTrue(VanillaItems::CROSSBOW()->equalsExact($player->getOffHandInventory()->getItemInHand()));
		}finally{
			$list->unregister($listener);
		}
	}

	public function testCancelledShotKeepsTheCrossbowLoaded() : void{
		$player = $this->player(25);
		$crossbow = VanillaItems::CROSSBOW()->setChargedItem(VanillaItems::ARROW());
		$player->getInventory()->setItemInHand($crossbow);
		$handler = static function(EntityShootBowEvent $event) : void{
			$event->cancel();
		};
		$list = HandlerListManager::global()->getListFor(EntityShootBowEvent::class);
		$listener = new RegisteredListener($handler, EventPriority::NORMAL, self::createStub(Plugin::class), false, new TimingsHandler("crossbow test"));
		$list->register($listener);
		try{
			$returnedItems = [];
			self::assertSame(ItemUseResult::FAIL, $crossbow->onClickAir($player, new Vector3(0, 0, 1), $returnedItems));
			self::assertTrue($crossbow->equalsExact($player->getInventory()->getItemInHand()));
			self::assertCount(1, $this->world->updateEntities);
			foreach($this->world->updateEntities as $entity){
				self::assertTrue($entity->isFlaggedForDespawn());
			}
		}finally{
			$list->unregister($listener);
		}
	}

	public function testBreakingDuringLoadingLeavesTheAmmunitionUntouched() : void{
		$player = $this->player(25);
		$rocket = VanillaItems::FIREWORK_ROCKET()->setCount(3);
		$player->getOffHandInventory()->setItem(0, $rocket);
		$crossbow = VanillaItems::CROSSBOW();
		$crossbow->setDamage($crossbow->getMaxDurability() - 1);
		$returnedItems = [];

		self::assertSame(ItemUseResult::SUCCESS, $crossbow->onReleaseUsing($player, $returnedItems));
		self::assertTrue($crossbow->isBroken());
		self::assertFalse($crossbow->isCharged());
		self::assertTrue($rocket->equalsExact($player->getOffHandInventory()->getItem(0)));
	}

	public function testReentrantEventsCannotFireASecondShotFromTheSameCharge() : void{
		$player = $this->player(25);
		$crossbow = VanillaItems::CROSSBOW()->setChargedItem(VanillaItems::ARROW());
		$player->getInventory()->setItemInHand($crossbow);
		$attemptedEvents = 0;
		$listener = function() use ($player, &$attemptedEvents) : void{
			++$attemptedEvents;
			$held = $player->getInventory()->getItemInHand();
			self::assertInstanceOf(Crossbow::class, $held);
			$returnedItems = [];
			self::assertSame(ItemUseResult::FAIL, $held->onClickAir($player, new Vector3(0, 0, 1), $returnedItems));
		};
		$shoot = new RegisteredListener(static function(EntityShootBowEvent $event) use ($listener) : void{ $listener(); },
			EventPriority::NORMAL, self::createStub(Plugin::class), false, new TimingsHandler("crossbow shoot test"));
		$launch = new RegisteredListener(static function(ProjectileLaunchEvent $event) use ($listener) : void{ $listener(); },
			EventPriority::NORMAL, self::createStub(Plugin::class), false, new TimingsHandler("crossbow launch test"));
		$shootList = HandlerListManager::global()->getListFor(EntityShootBowEvent::class);
		$launchList = HandlerListManager::global()->getListFor(ProjectileLaunchEvent::class);
		$shootList->register($shoot);
		$launchList->register($launch);
		try{
			$returnedItems = [];
			self::assertSame(ItemUseResult::SUCCESS, $crossbow->onClickAir($player, new Vector3(0, 0, 1), $returnedItems));
			self::assertSame(2, $attemptedEvents);
			self::assertCount(1, $this->world->updateEntities);
			self::assertTrue(VanillaItems::CROSSBOW()->equalsExact($player->getInventory()->getItemInHand()));
		}finally{
			$shootList->unregister($shoot);
			$launchList->unregister($launch);
		}
	}

	public function testShootListenerCannotSwitchToAnIdenticallyChargedSlot() : void{
		$player = $this->player(25);
		$inventory = $player->getInventory();
		$crossbow = VanillaItems::CROSSBOW()->setChargedItem(VanillaItems::ARROW());
		$inventory->setItemInHand($crossbow);
		$inventory->setItem(1, $crossbow);
		$list = HandlerListManager::global()->getListFor(EntityShootBowEvent::class);
		$listener = new RegisteredListener(
			static function(EntityShootBowEvent $event) use ($inventory) : void{ $inventory->setHeldItemIndex(1); },
			EventPriority::NORMAL,
			self::createStub(Plugin::class),
			false,
			new TimingsHandler("crossbow held slot test")
		);
		$list->register($listener);
		try{
			$returnedItems = [];
			self::assertSame(ItemUseResult::FAIL, $crossbow->onClickAir($player, new Vector3(0, 0, 1), $returnedItems));
			self::assertTrue($crossbow->equalsExact($inventory->getItem(0)));
			self::assertTrue($crossbow->equalsExact($inventory->getItem(1)));
			self::assertCount(1, $this->world->updateEntities);
			foreach($this->world->updateEntities as $entity){
				self::assertTrue($entity->isFlaggedForDespawn());
			}
		}finally{
			$list->unregister($listener);
		}
	}

	public function testLaunchListenerChangingGameModeAbortsTheWholeUnpaidVolley() : void{
		$player = $this->player(25);
		$crossbow = VanillaItems::CROSSBOW()->setChargedItem(VanillaItems::ARROW());
		$crossbow->addEnchantment(new EnchantmentInstance(VanillaEnchantments::MULTISHOT(), 1));
		$player->getInventory()->setItemInHand($crossbow);
		$attempts = 0;
		$list = HandlerListManager::global()->getListFor(ProjectileLaunchEvent::class);
		$listener = new RegisteredListener(
			function(ProjectileLaunchEvent $event) use (&$attempts) : void{
				if(++$attempts === 2){
					$this->gameMode = GameMode::CREATIVE;
				}
			},
			EventPriority::NORMAL,
			self::createStub(Plugin::class),
			false,
			new TimingsHandler("crossbow game mode test")
		);
		$list->register($listener);
		try{
			$returnedItems = [];
			self::assertSame(ItemUseResult::FAIL, $crossbow->onClickAir($player, new Vector3(0, 0, 1), $returnedItems));
			self::assertTrue($crossbow->equalsExact($player->getInventory()->getItemInHand()));
			self::assertCount(2, $this->world->updateEntities);
			foreach($this->world->updateEntities as $entity){
				self::assertTrue($entity->isFlaggedForDespawn());
			}
		}finally{
			$list->unregister($listener);
		}
	}

	public function testLaunchListenerReplacingTheHeldItemPreservesTheReplacement() : void{
		$player = $this->player(25);
		$inventory = $player->getInventory();
		$crossbow = VanillaItems::CROSSBOW()->setChargedItem(VanillaItems::ARROW());
		$inventory->setItemInHand($crossbow);
		$replacement = VanillaItems::STICK();
		$list = HandlerListManager::global()->getListFor(ProjectileLaunchEvent::class);
		$listener = new RegisteredListener(
			static function(ProjectileLaunchEvent $event) use ($inventory, $replacement) : void{ $inventory->setItemInHand($replacement); },
			EventPriority::NORMAL,
			self::createStub(Plugin::class),
			false,
			new TimingsHandler("crossbow held item test")
		);
		$list->register($listener);
		try{
			$returnedItems = [];
			self::assertSame(ItemUseResult::FAIL, $crossbow->onClickAir($player, new Vector3(0, 0, 1), $returnedItems));
			self::assertTrue($replacement->equalsExact($inventory->getItemInHand()));
			self::assertCount(1, $this->world->updateEntities);
			foreach($this->world->updateEntities as $entity){
				self::assertTrue($entity->isFlaggedForDespawn());
			}
		}finally{
			$list->unregister($listener);
		}
	}

	public function testReturningActionItemsDoesNotDischargeAnotherSlotAfterTheShotCommits() : void{
		$player = $this->player(25);
		$inventory = $player->getInventory();
		(new \ReflectionProperty(Human::class, "inventory"))->setValue($player, $inventory);
		$loaded = VanillaItems::CROSSBOW()->setChargedItem(VanillaItems::ARROW());
		$inventory->setItemInHand($loaded);
		$inventory->setItem(1, $loaded);
		$inventory->getListeners()->add(CallbackInventoryListener::onAnyChange(fn() => $inventory->setHeldItemIndex(1)));
		$actionItem = clone $loaded;
		$returnedItems = [];

		self::assertSame(ItemUseResult::SUCCESS, $actionItem->onClickAir($player, new Vector3(0, 0, 1), $returnedItems));
		self::assertSame(1, $inventory->getHeldItemIndex());
		(new \ReflectionMethod(Player::class, "returnItemsFromAction"))->invoke($player, Hand::MAINHAND, $loaded, $actionItem, $returnedItems);

		self::assertTrue(VanillaItems::CROSSBOW()->equalsExact($inventory->getItem(0)));
		self::assertTrue($loaded->equalsExact($inventory->getItem(1)));
	}

	public function testPartialCancellationStillFiresThePluginsReplacementAndUsesTheCharge() : void{
		$player = $this->player(25);
		$crossbow = VanillaItems::CROSSBOW()->setChargedItem(VanillaItems::ARROW());
		$crossbow->addEnchantment(new EnchantmentInstance(VanillaEnchantments::MULTISHOT(), 1));
		$player->getInventory()->setItemInHand($crossbow);
		$replacement = new Zombie($player->getLocation());
		$replacement->setMotion(new Vector3(0, 0, 1));
		$shootCalls = 0;
		$launchCalls = 0;
		$shoot = new RegisteredListener(
			static function(EntityShootBowEvent $event) use ($replacement, &$shootCalls) : void{
				switch(++$shootCalls){
					case 2:
						$event->setProjectile($replacement);
						$event->setForce(2.0);
						break;
					case 3:
						$event->cancel();
						break;
				}
			},
			EventPriority::NORMAL,
			self::createStub(Plugin::class),
			false,
			new TimingsHandler("crossbow replacement test")
		);
		$launch = new RegisteredListener(
			static function(ProjectileLaunchEvent $event) use (&$launchCalls) : void{
				++$launchCalls;
				$event->cancel();
			},
			EventPriority::NORMAL,
			self::createStub(Plugin::class),
			false,
			new TimingsHandler("crossbow partial launch test")
		);
		$shootList = HandlerListManager::global()->getListFor(EntityShootBowEvent::class);
		$launchList = HandlerListManager::global()->getListFor(ProjectileLaunchEvent::class);
		$shootList->register($shoot);
		$launchList->register($launch);
		try{
			$returnedItems = [];
			self::assertSame(ItemUseResult::SUCCESS, $crossbow->onClickAir($player, new Vector3(0, 0, 1), $returnedItems));
			self::assertSame(3, $shootCalls);
			self::assertSame(1, $launchCalls);
			self::assertFalse($replacement->isFlaggedForDespawn());
			self::assertEqualsWithDelta(2.0, $replacement->getMotion()->z, 0.00001);
			$expected = (clone $crossbow)->setChargedItem(null);
			self::assertTrue($expected->equalsExact($player->getInventory()->getItemInHand()));
			foreach($this->world->updateEntities as $entity){
				if($entity !== $replacement){
					self::assertTrue($entity->isClosed() || $entity->isFlaggedForDespawn());
				}
			}
		}finally{
			$shootList->unregister($shoot);
			$launchList->unregister($launch);
		}
	}

	public function testPiercingHitsNearestTargetsAndStopsAtItsLimit() : void{
		$world = self::createStub(World::class);
		$world->method("getServer")->willReturn(self::createStub(Server::class));
		$world->method("isLoaded")->willReturn(true);
		$world->method("getBlockAt")->willReturn(VanillaBlocks::AIR());

		$first = new PiercingTestTarget(new Location(0, 64, 1, $world, 0, 0));
		$second = new PiercingTestTarget(new Location(0, 64, 2, $world, 0, 0));
		$third = new PiercingTestTarget(new Location(0, 64, 3, $world, 0, 0));
		$world->method("getCollidingEntities")->willReturnCallback(static function(AxisAlignedBB $box, Entity $arrow) use ($first, $second, $third) : array{
			$result = [];
			foreach([$third, $first, $second] as $entity){
				if($box->intersectsWith($entity->getBoundingBox()) && $arrow->canCollideWith($entity)){
					$result[] = $entity;
				}
			}
			return $result;
		});

		$arrow = new PiercingTestArrow(new Location(0, 65, 0, $world, 0, 0), null, false);
		$arrow->setPiercingLevel(1);
		$arrow->setMotion(new Vector3(0, 0, 4));
		$arrow->traceMovement();
		self::assertSame(1, $first->hits);
		self::assertSame(1, $second->hits);
		self::assertSame(0, $third->hits);
		self::assertTrue($arrow->isFlaggedForDespawn());
	}
}

final class PiercingTestArrow extends ArrowEntity{
	public function traceMovement() : void{
		$motion = $this->getMotion();
		$this->move($motion->x, $motion->y, $motion->z);
	}
}

final class PiercingTestTarget extends Zombie{
	public int $hits = 0;

	public function attack(EntityDamageEvent $source) : void{
		++$this->hits;
	}
}
