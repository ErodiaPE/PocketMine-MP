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

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use pocketmine\block\Block;
use pocketmine\block\VanillaBlocks;
use pocketmine\entity\Location;
use pocketmine\entity\projectile\RiptideAttack;
use pocketmine\entity\projectile\Trident as TridentProjectile;
use pocketmine\entity\Zombie;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\inventory\Hand;
use pocketmine\inventory\PlayerInventory;
use pocketmine\inventory\PlayerOffHandInventory;
use pocketmine\item\enchantment\EnchantmentInstance;
use pocketmine\item\enchantment\VanillaEnchantments;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;
use pocketmine\math\RayTraceResult;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\BedrockExperiments;
use pocketmine\player\Player;
use pocketmine\Server;
use pocketmine\ServerConfigGroup;
use pocketmine\ServerProperties;
use pocketmine\utils\Config;
use pocketmine\world\World;
use pocketmine\world\WorldManager;
use Ramsey\Uuid\Uuid;
use function array_fill;
use function reset;

final class TridentTest extends TestCase{

	private Server&MockObject $server;
	private World&MockObject $world;

	protected function setUp() : void{
		$this->server = self::createMock(Server::class);
		$this->world = self::createMock(World::class);
		$this->world->method("getServer")->willReturn($this->server);
		$this->world->method("isLoaded")->willReturn(true);
		$this->world->method("getBlockAt")->willReturn(VanillaBlocks::AIR());
	}

	private function makePlayer(bool $wet = false, bool $creative = false, Hand $hand = Hand::MAINHAND) : Player&MockObject{
		$location = new Location(0, 64, 0, $this->world, 0, 0);
		$player = self::createMock(TridentTestPlayer::class);
		$inventory = new PlayerInventory($player);
		$player->method("getInventory")->willReturn($inventory);
		$player->method("getId")->willReturn(101);
		$player->method("getUniqueId")->willReturn(Uuid::uuid4());
		$player->method("getWorld")->willReturn($this->world);
		$player->method("getServer")->willReturn($this->server);
		$this->server->method("getExperiments")->willReturn(new BedrockExperiments(["offhand_parity" => $hand === Hand::OFFHAND], self::createStub(\Logger::class)));
		$player->method("getInteractionHand")->willReturn($hand);
		$player->method("getOffHandInventory")->willReturn(new PlayerOffHandInventory($player));
		$player->method("getLocation")->willReturn($location);
		$player->method("getPosition")->willReturn($location);
		$player->method("getEyePos")->willReturn(new Vector3(0, 65.62, 0));
		$player->method("getDirectionVector")->willReturn(new Vector3(0, 0, 1));
		$player->method("getItemUseDuration")->willReturn(10);
		$player->method("getBoundingBox")->willReturn(new AxisAlignedBB(-0.3, 64, 3.7, 0.3, 65.8, 4.3));
		$player->method("isConnected")->willReturn(true);
		$player->method("isAlive")->willReturn(true);
		$player->method("isWet")->willReturn($wet);
		$player->method("isCreative")->willReturn($creative);
		$player->method("hasFiniteResources")->willReturn(!$creative);

		$manager = self::createStub(WorldManager::class);
		$manager->method("findEntity")->willReturn($player);
		$this->server->method("getWorldManager")->willReturn($manager);
		$this->server->method("getPlayerByRawUUID")->with($player->getUniqueId()->getBytes())->willReturn($player);
		$config = self::createStub(Config::class);
		$config->method("get")->willReturnMap([[ServerProperties::PVP, false, true]]);
		$this->server->method("getConfigGroup")->willReturn(new ServerConfigGroup($config, $config));
		return $player;
	}

	public function testRiptideRequiresWaterOrRain() : void{
		$player = $this->makePlayer();
		$player->expects(self::never())->method("setMotion");
		$trident = VanillaItems::TRIDENT();
		$trident->addEnchantment(new EnchantmentInstance(VanillaEnchantments::RIPTIDE(), 1));

		$returnedItems = [];
		self::assertFalse($trident->canStartUsingItem($player));
		self::assertSame(ItemUseResult::FAIL, $trident->onReleaseUsing($player, $returnedItems));
		self::assertSame(0, $trident->getDamage());
	}

	public function testRiptideAppliesSplashAndConsumesDurabilityOnce() : void{
		$player = $this->makePlayer(wet: true);
		$trident = VanillaItems::TRIDENT();
		$trident->addEnchantment(new EnchantmentInstance(VanillaEnchantments::RIPTIDE(), 3));
		$trident->addEnchantment(new EnchantmentInstance(VanillaEnchantments::IMPALING(), 1));
		$player->getInventory()->setItemInHand($trident);

		$motions = [];
		$player->expects(self::exactly(2))->method("setMotion")->willReturnCallback(static function(Vector3 $motion) use (&$motions) : bool{
			$motions[] = $motion;
			return true;
		});
		$targets = [];
		foreach([[true, 0, 10.0], [false, 2, 8.0]] as [$wet, $x, $expected]){
			$target = self::createMock(TridentTestTarget::class);
			$target->method("getWorld")->willReturn($this->world);
			$target->method("getBoundingBox")->willReturn(new AxisAlignedBB($x - 0.3, 64, 2.7, $x + 0.3, 65.8, 3.3));
			$target->method("isAlive")->willReturn(true);
			$target->method("canBeCollidedWith")->willReturn(true);
			$target->method("isWet")->willReturn($wet);
			$target->expects(self::once())->method("attack")->willReturnCallback(static function(EntityDamageEvent $event) use ($expected) : void{
				self::assertSame($expected, $event->getFinalDamage());
			});
			$targets[] = $target;
		}
		$this->world->method("getNearbyEntities")->willReturn([$targets[0]], $targets);

		$returnedItems = [];
		self::assertSame(ItemUseResult::SUCCESS, $trident->onReleaseUsing($player, $returnedItems));
		self::assertTrue(RiptideAttack::isActive($player));
		self::assertSame(0, $trident->getDamage());

		RiptideAttack::checkMovement($player, $player->getLocation(), new Location(0, 64, 4, $this->world, 0, 0));
		self::assertFalse(RiptideAttack::isActive($player));
		self::assertSame(3.0, $motions[0]->length());
		self::assertSame(0.0, $motions[1]->length());
		$held = $player->getInventory()->getItemInHand();
		self::assertInstanceOf(Trident::class, $held);
		self::assertSame(1, $held->getDamage());
	}

	public function testImpalingRoundsTheBonusAndRequiresWetTarget() : void{
		$item = VanillaItems::TRIDENT();
		$item->addEnchantment(new EnchantmentInstance(VanillaEnchantments::IMPALING(), 3));
		$projectile = new TridentTestProjectile(new Location(0, 64, 0, $this->world, 0, 0), $item, null);
		foreach([[true, 15.0], [false, 8.0]] as [$wet, $expected]){
			$target = self::createMock(TridentTestTarget::class);
			$target->method("isAlive")->willReturn(true);
			$target->method("isWet")->willReturn($wet);
			$target->expects(self::once())->method("attack")->willReturnCallback(static function(EntityDamageEvent $event) use ($expected) : void{
				self::assertSame($expected, $event->getFinalDamage());
			});
			$projectile->hitEntity($target);
		}
		$projectile->close();
	}

	public function testChannelingHitsAnExposedEntityDuringThunder() : void{
		$location = new Location(0, 64, 0, $this->world, 0, 0);
		$this->world->method("isThundering")->willReturn(true);
		$this->world->method("isRainingAt")->willReturn(true, false, true);
		$this->world->expects(self::once())->method("strikeLightning")->with($location, null);
		$trident = VanillaItems::TRIDENT();
		$trident->addEnchantment(new EnchantmentInstance(VanillaEnchantments::CHANNELING(), 1));
		$projectile = new TridentTestProjectile($location, $trident, null);

		foreach([false, false, true] as $cancelled){
			$target = self::createMock(TridentTestTarget::class);
			$target->method("getWorld")->willReturn($this->world);
			$target->method("getPosition")->willReturn($location);
			$target->method("isAlive")->willReturn(true);
			$target->method("attack")->willReturnCallback(static function(EntityDamageEvent $event) use ($cancelled) : void{
				if($cancelled){
					$event->cancel();
				}
			});
			$projectile->hitEntity($target);
		}
		$projectile->close();
	}

	public function testChannelingHitsALightningRodDuringRain() : void{
		$this->world->method("isRaining")->willReturn(true);
		$this->world->method("isThundering")->willReturn(false);
		$this->world->method("getHighestBlockAt")->willReturn(64);
		$this->world->expects(self::once())->method("strikeLightning")->with(new Vector3(0.5, 64, 0.5), null);
		$location = new Location(0, 64, 0, $this->world, 0, 0);
		$trident = VanillaItems::TRIDENT();
		$trident->addEnchantment(new EnchantmentInstance(VanillaEnchantments::CHANNELING(), 1));
		$projectile = new TridentTestProjectile($location, $trident, null);
		$rod = VanillaBlocks::LIGHTNING_ROD();
		$rod->position($this->world, 0, 64, 0);
		self::hitBlock($projectile, $rod);
		$projectile->close();
	}

	public function testLoyaltyReturnsAfterHittingAnEntityWithoutWaitingForABlock() : void{
		$player = $this->makePlayer();
		$trident = VanillaItems::TRIDENT();
		$trident->addEnchantment(new EnchantmentInstance(VanillaEnchantments::LOYALTY(), 1));
		$projectile = new TridentTestProjectile(new Location(0, 65.62, 0, $this->world, 0, 0), $trident, $player);
		$target = self::createMock(TridentTestTarget::class);
		$target->method("isAlive")->willReturn(true);
		$projectile->hitEntity($target);
		$projectile->onUpdate(1);
		self::assertTrue($projectile->isFlaggedForDespawn());
		self::assertTrue($player->getInventory()->contains($trident));
		$projectile->close();
	}

	public function testLoyaltyReturnsToEmptyOffHandAndPreservesAnOccupiedHand() : void{
		$player = $this->makePlayer(hand: Hand::OFFHAND);
		$trident = VanillaItems::TRIDENT();
		$trident->addEnchantment(new EnchantmentInstance(VanillaEnchantments::LOYALTY(), 1));
		$target = self::createMock(TridentTestTarget::class);
		$target->method("isAlive")->willReturn(true);
		foreach([VanillaItems::AIR(), VanillaItems::SHIELD()] as $offHand){
			$player->getOffHandInventory()->setItemInHand($offHand);
			$projectile = new TridentTestProjectile(new Location(0, 65.62, 0, $this->world, 0, 0), $trident, $player);
			$projectile->hitEntity($target);
			$projectile->onUpdate(1);
			self::assertTrue($projectile->isFlaggedForDespawn());
			self::assertTrue(($offHand->isNull() ? $trident : $offHand)->equalsExact($player->getOffHandInventory()->getItemInHand()));
			self::assertSame(!$offHand->isNull(), $player->getInventory()->contains($trident));
			$projectile->close();
		}
	}

	public function testLoyaltyRestoresTheOriginalSlotAfterReload() : void{
		$player = $this->makePlayer();
		$player->getInventory()->setHeldItemIndex(2);
		$trident = VanillaItems::TRIDENT();
		$trident->setDamage(17);
		$trident->addEnchantment(new EnchantmentInstance(VanillaEnchantments::LOYALTY(), 3));
		$location = new Location(0, 65.62, 0, $this->world, 0, 0);
		$projectile = new TridentProjectile($location, $trident, $player);
		$stone = VanillaBlocks::STONE();
		$stone->position($this->world, 0, 65, 1);
		self::hitBlock($projectile, $stone);
		$projectile->onUpdate(4);
		self::assertTrue($player->getInventory()->getItem(2)->isNull());
		$nbt = $projectile->saveNBT();
		$projectile->close();

		$player->getInventory()->setHeldItemIndex(3);
		$reloaded = new TridentProjectile($location, $trident, null, $nbt);
		$reloaded->onUpdate(5);
		self::assertTrue($reloaded->isFlaggedForDespawn());
		self::assertTrue($player->getInventory()->getItem(2)->equalsExact($trident));
		self::assertTrue($player->getInventory()->getItem(3)->isNull());
		$reloaded->onUpdate(20);
		self::assertCount(1, $player->getInventory()->getContents());
		$reloaded->close();
	}

	public function testLoyaltyWaitsForSpaceInAFullInventory() : void{
		$player = $this->makePlayer();
		$inventory = $player->getInventory();
		$inventory->setContents(array_fill(0, $inventory->getSize(), VanillaItems::DIAMOND()->setCount(64)));
		$trident = VanillaItems::TRIDENT();
		$trident->addEnchantment(new EnchantmentInstance(VanillaEnchantments::LOYALTY(), 3));
		$projectile = new TridentProjectile(new Location(0, 65.62, 4, $this->world, 0, 0), $trident, $player);
		$stone = VanillaBlocks::STONE();
		$stone->position($this->world, 0, 65, 4);
		self::hitBlock($projectile, $stone);

		$projectile->onUpdate(5);
		self::assertEqualsWithDelta(2.5, $projectile->getMotion()->length(), 1e-8);
		for($tick = 6; $tick <= 9; ++$tick){
			$projectile->onUpdate($tick);
		}
		self::assertFalse($projectile->isFlaggedForDespawn());

		$inventory->clear(2);
		for($tick = 10; $tick <= 30 && !$projectile->isFlaggedForDespawn(); ++$tick){
			$projectile->onUpdate($tick);
		}
		self::assertTrue($projectile->isFlaggedForDespawn());
		self::assertTrue($inventory->getItem(2)->equalsExact($trident));
		$projectile->close();
	}

	public function testCreativeLoyaltyCannotDuplicateTheTrident() : void{
		$player = $this->makePlayer(creative: true);
		$trident = VanillaItems::TRIDENT();
		$trident->addEnchantment(new EnchantmentInstance(VanillaEnchantments::LOYALTY(), 3));
		$player->getInventory()->setItemInHand($trident);

		$returnedItems = [];
		self::assertSame(ItemUseResult::SUCCESS, $trident->onReleaseUsing($player, $returnedItems));
		self::assertSame(1, $trident->getCount());
		$projectiles = $this->world->updateEntities;
		self::assertCount(1, $projectiles);
		$projectile = reset($projectiles);
		self::assertInstanceOf(TridentProjectile::class, $projectile);
		$blockHit = new \ReflectionProperty(TridentProjectile::class, "blockHit");
		$blockHit->setValue($projectile, new Vector3(0, 65, 1));
		$projectile->onUpdate(5);
		self::assertTrue($projectile->isFlaggedForDespawn());
		self::assertCount(1, $player->getInventory()->getContents());
		$projectile->close();
	}

	private static function hitBlock(TridentProjectile $projectile, Block $block) : void{
		(new \ReflectionMethod(TridentProjectile::class, "onHitBlock"))->invoke(
			$projectile,
			$block,
			new RayTraceResult(AxisAlignedBB::one(), Facing::UP, $projectile->getPosition())
		);
	}
}

final class TridentTestProjectile extends TridentProjectile{

	public function hitEntity(Zombie $target) : void{
		$this->onHitEntity($target, new RayTraceResult(AxisAlignedBB::one(), Facing::UP, $this->getPosition()));
	}
}

class TridentTestPlayer extends Player{

	public function __destruct(){}
}

class TridentTestTarget extends Zombie{

	public function __destruct(){}
}
