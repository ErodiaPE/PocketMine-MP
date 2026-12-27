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

namespace pmmp\TesterPlugin;

use pocketmine\block\utils\SlabType;
use pocketmine\block\VanillaBlocks;
use pocketmine\block\Water;
use pocketmine\entity\Entity;
use pocketmine\entity\Location;
use pocketmine\entity\object\ExperienceOrb;
use pocketmine\entity\object\ItemEntity;
use pocketmine\entity\projectile\FishingHook;
use pocketmine\entity\Zombie;
use pocketmine\inventory\PlayerInventory;
use pocketmine\item\FishingRod;
use pocketmine\item\VanillaItems;
use pocketmine\math\Vector3;
use pocketmine\player\GameMode;
use pocketmine\player\Player;
use Ramsey\Uuid\Uuid;
use function abs;

final class FishingTest extends Test{
	public function __construct(private Main $plugin){
		parent::__construct($plugin->getLogger(), "Fishing", "Cast into shallow water, miss a bite, then reel in a catch");
	}

	public function run() : void{
		$server = $this->plugin->getServer();
		$world = $server->getWorldManager()->getDefaultWorld() ?? throw new TestFailedException("Missing default world");
		$spawn = $world->getSpawnLocation();
		$world->getOrLoadChunkAtPosition($spawn);
		$x = ($spawn->getFloorX() & ~15) + 8;
		$y = $world->getMaxY() - 3;
		$z = ($spawn->getFloorZ() & ~15) + 8;

		// A steep cast from the bank crosses the surface of a single source block.
		$player = new class(new Location($x + 0.5, $y, $z - 0.25, $world, 0, 63.4)) extends Player{
			/** @phpstan-ignore constructor.missingParentCall (sessionless test player) */
			public function __construct(Location $location){
				$this->id = Entity::nextRuntimeId();
				$this->server = $location->getWorld()->getServer();
				$this->location = $location;
				$this->size = $this->getInitialSizeInfo();
				$this->recalculateBoundingBox();
				$this->uuid = Uuid::uuid4();
				$this->username = $this->displayName = "FishingTester";
				$this->gamemode = GameMode::SURVIVAL;
				$this->inventory = new PlayerInventory($this);
			}

			public function isConnected() : bool{
				return true;
			}

			public function __destruct(){}
		};
		$player->getInventory()->setItemInHand(VanillaItems::FISHING_ROD());
		$water = VanillaBlocks::WATER();
		$originalBlocks = [];
		$existingEntities = $world->getEntities();
		$world->addEntity($player);
		try{
			foreach([
				[new Vector3($x, $y - 1, $z - 1), VanillaBlocks::STONE()],
				[new Vector3($x, $y - 1, $z), VanillaBlocks::STONE()],
				[new Vector3($x, $y, $z - 1), VanillaBlocks::AIR()],
				[new Vector3($x, $y + 1, $z - 1), VanillaBlocks::AIR()],
				[new Vector3($x, $y, $z), $water],
				[new Vector3($x, $y + 1, $z), VanillaBlocks::AIR()],
				[new Vector3($x, $y + 2, $z), VanillaBlocks::AIR()],
			] as [$position, $block]){
				$originalBlocks[] = [$position, $world->getBlock($position)];
				$world->setBlock($position, $block, false);
			}

			$this->checkWaterloggedSlabs($player, new Location($x + 0.5, $y + 1.25, $z + 0.5, $world, 0, 0));

			if(!$player->useHeldItem()){
				throw new TestFailedException("Failed to cast the fishing rod");
			}
			$hook = FishingRod::getFishingHook($player) ?? throw new TestFailedException("Casting did not create a fishing hook");
			$tick = $server->getTick();
			for($i = 0; $i < 4; ++$i){
				$hook->onUpdate(++$tick);
			}
			if($hook->hasGravity() || !$world->getBlock($hook->getPosition()) instanceof Water){
				throw new TestFailedException("The hook did not enter the shallow water");
			}

			for($i = 0; $i < 20; ++$i){
				$hook->onUpdate(++$tick);
			}
			$surface = $y + 1 - $water->getFluidHeightPercent();
			if(abs($hook->getPosition()->y - $surface) > 0.05 || $hook->hasBite()){
				throw new TestFailedException("The hook did not float at the surface while waiting for a bite");
			}

			$tick = $this->waitForBite($hook, $tick);
			for($i = 0; $i < 60 && $hook->hasBite(); ++$i){
				$hook->onUpdate(++$tick);
			}
			if($hook->hasBite() || FishingRod::getFishingHook($player) !== $hook){
				throw new TestFailedException("The missed bite did not leave the hook ready to fish again");
			}

			$this->waitForBite($hook, $tick);
			$beforeReeling = $world->getEntities();
			if(!$player->useHeldItem() || FishingRod::getFishingHook($player) !== null || !$hook->isFlaggedForDespawn()){
				throw new TestFailedException("Reeling did not collect the hook");
			}
			$rod = $player->getInventory()->getItemInHand();
			if(!$rod instanceof FishingRod || $rod->getDamage() !== 1){
				throw new TestFailedException("Reeling a catch should consume one point of rod durability");
			}

			$catches = 0;
			$xp = 0;
			foreach($world->getEntities() as $id => $entity){
				if(isset($beforeReeling[$id])){
					continue;
				}
				if($entity instanceof ItemEntity && !$entity->getItem()->isNull()){
					++$catches;
				}elseif($entity instanceof ExperienceOrb){
					$xp += $entity->getXpValue();
				}
			}
			if($catches !== 1 || $xp < 1 || $xp > 6){
				throw new TestFailedException("Expected one caught item and 1 to 6 XP, got $catches item drops and $xp XP");
			}
			$this->checkCollisions($player, new Location($x + 3.5, $y + 1, $z + 0.5, $world, 0, 0));
			$this->checkWaterExit($player, new Location($x + 0.5, $y + 0.5, $z + 0.5, $world, 0, 0));
		}finally{
			foreach($world->getEntities() as $id => $entity){
				if(!isset($existingEntities[$id]) && (
					$entity instanceof ItemEntity || $entity instanceof ExperienceOrb ||
					($entity instanceof FishingHook && $entity->getOwningEntityId() === $player->getId())
				)){
					$entity->close();
				}
			}
			$world->removeEntity($player);
			foreach($originalBlocks as [$position, $block]){
				$world->setBlock($position, $block, false);
			}
		}
		$this->setResult(self::RESULT_OK);
	}

	private function checkWaterloggedSlabs(Player $player, Location $start) : void{
		$world = $start->getWorld();
		$position = $start->down();
		$water = VanillaBlocks::WATER();
		foreach([SlabType::BOTTOM, SlabType::TOP] as $slabType){
			$world->setBlock($position, VanillaBlocks::OAK_SLAB()->setSlabType($slabType), false);
			$hook = new FishingHook($start, $player, 0, 0);
			try{
				$hook->setMotion(new Vector3(0, -0.75, 0));
				$hook->launch();
				$tick = $this->plugin->getServer()->getTick();
				for($i = 0; $i < 20; ++$i){
					$hook->onUpdate(++$tick);
				}
				if($slabType === SlabType::BOTTOM){
					$surface = $position->getFloorY() + 1 - $water->getFluidHeightPercent();
					if($hook->hasGravity() || abs($hook->getPosition()->y - $surface) > 0.05 || $hook->reel($player) !== 0){
						throw new TestFailedException("The hook should float above a waterlogged bottom slab");
					}
				}elseif($hook->reel($player) !== 2){
					throw new TestFailedException("The hook should hit a waterlogged top slab");
				}
			}finally{
				$hook->close();
			}
		}
		$world->setBlock($position, $water, false);
	}

	private function checkCollisions(Player $player, Location $start) : void{
		$world = $start->getWorld();
		$targetPosition = Location::fromObject($start->add(0, 0, 1.5), $world);
		foreach([3, 5] as $expectedWear){
			$target = $expectedWear === 3 ? new ItemEntity($targetPosition, VanillaItems::BONE()) : new Zombie($targetPosition);
			$hook = new FishingHook($start, $player, 0, 0);
			try{
				$health = $target->getHealth();
				$hook->setMotion(new Vector3(0, 0.1, 2));
				$hook->launch();
				$hook->onUpdate($this->plugin->getServer()->getTick() + 1);
				if($hook->getTargetEntity() !== $target || $target->getHealth() !== $health){
					throw new TestFailedException("The hook should attach to the target without damaging it");
				}
				if($hook->reel($player) !== $expectedWear || $target->getMotion()->x >= 0){
					throw new TestFailedException("The hooked target should be pulled towards the player");
				}
			}finally{
				$hook->close();
				$target->close();
			}
		}
	}

	private function checkWaterExit(Player $player, Location $start) : void{
		$hook = new FishingHook($start, $player, 0, 0);
		try{
			$hook->setMotion(new Vector3(1, 0, 0));
			$hook->launch();
			$tick = $this->plugin->getServer()->getTick();
			$hook->onUpdate($tick + 1);
			$hook->onUpdate($tick + 2);
			if($hook->getPosition()->x <= $start->x + 1 || !$hook->hasGravity() || $hook->reel($player) !== 0){
				throw new TestFailedException("A hook leaving water must continue its flight and reel in freely");
			}
		}finally{
			$hook->close();
		}
	}

	private function waitForBite(FishingHook $hook, int $tick) : int{
		// Unpopulated skylight can slow the wait even in the open.
		for($i = 0; $i < 2000; ++$i){
			$hook->onUpdate(++$tick);
			if($hook->isFlaggedForDespawn()){
				throw new TestFailedException("The hook despawned while waiting for a bite");
			}
			if($hook->hasBite()){
				return $tick;
			}
		}
		throw new TestFailedException("The hook did not get a bite within 2000 ticks");
	}
}
