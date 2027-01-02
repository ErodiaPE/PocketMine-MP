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

namespace pocketmine\world;

use pocketmine\block\Block;
use pocketmine\block\RuntimeBlockStateRegistry;
use pocketmine\block\TNT;
use pocketmine\block\utils\SupportType;
use pocketmine\block\VanillaBlocks;
use pocketmine\entity\Attribute;
use pocketmine\entity\Entity;
use pocketmine\entity\Living;
use pocketmine\entity\object\ItemEntity;
use pocketmine\entity\object\PrimedTNT;
use pocketmine\event\block\BlockExplodeEvent;
use pocketmine\event\entity\EntityDamageByBlockEvent;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\event\entity\EntityExplodeEvent;
use pocketmine\event\entity\EntityMotionEvent;
use pocketmine\item\Item;
use pocketmine\item\VanillaItems;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\math\VoxelRayTrace;
use pocketmine\utils\AssumptionFailedError;
use pocketmine\utils\Utils;
use pocketmine\world\format\SubChunk;
use pocketmine\world\particle\ExplosionParticle;
use pocketmine\world\sound\ExplodeSound;
use pocketmine\world\utils\SubChunkExplorer;
use pocketmine\world\utils\SubChunkExplorerStatus;
use function array_map;
use function blast_exposure;
use function blast_rays;
use function ceil;
use function count;
use function floor;
use function function_exists;
use function max;
use function min;
use function mt_rand;
use function sqrt;

class Explosion{
	public const DEFAULT_FIRE_CHANCE = 1.0 / 3.0;
	private const DROP_STACK_SIZE = 16;

	private int $rays = 16;
	public World $world;

	/**
	 * @var Block[]
	 * @phpstan-var array<int, Block>
	 */
	public array $affectedBlocks = [];
	public float $stepLen = 0.3;
	/** @var Block[] */
	private array $fireIgnitions = [];

	public function __construct(
		public Position $source,
		public float $radius,
		private Entity|Block|null $what = null,
		private float $fireChance = 0.0
	){
		if(!$this->source->isValid()){
			throw new \InvalidArgumentException("Position does not have a valid world");
		}
		$this->world = $this->source->getWorld();
		Utils::checkFloatNotInfOrNaN("fireChance", $fireChance);
		if($fireChance < 0.0 || $fireChance > 1.0){
			throw new \InvalidArgumentException("Fire chance must be a number between 0 and 1.");
		}
		if($radius <= 0){
			throw new \InvalidArgumentException("Explosion radius must be greater than 0, got $radius");
		}
	}

	/**
	 * Calculates which blocks will be destroyed by this explosion. If explodeB() is called without calling this, no blocks
	 * will be destroyed.
	 */
	public function explodeA() : bool{
		if($this->radius < 0.1){
			return false;
		}

		$incendiary = $this->fireChance > 0;
		//fire needs the air blocks above the ground, nothing else does
		$hits = $this->stepLen === 0.3 && $this->radius <= 512 && function_exists('blast_rays') ?
			blast_rays(
				$this->source->x, $this->source->y, $this->source->z, $this->radius,
				$this->world->getMinY(), $this->world->getMaxY(), Block::EMPTY_STATE_ID, $incendiary,
				RuntimeBlockStateRegistry::getInstance()->blastResistance, $this->loadSection(...)
			) :
			$this->castRays($incendiary);

		for($i = 0, $count = count($hits); $i < $count; $i += 3){
			[$x, $y, $z] = [$hits[$i], $hits[$i + 1], $hits[$i + 2]];
			if(isset($this->affectedBlocks[World::blockHash($x, $y, $z)])){
				continue;
			}
			foreach($this->world->getBlockAt($x, $y, $z, true, false)->getAffectedBlocks() as $affectedBlock){
				$pos = $affectedBlock->getPosition();
				$posHash = World::blockHash($pos->x, $pos->y, $pos->z);
				if($incendiary && Utils::getRandomFloat() <= $this->fireChance){
					$this->fireIgnitions[$posHash] = $affectedBlock;
				}elseif($affectedBlock->getStateId() === Block::EMPTY_STATE_ID){
					continue;
				}
				$this->affectedBlocks[$posHash] = $affectedBlock;
			}
		}

		return true;
	}

	/**
	 * Reference implementation of blast_rays(), see native/blast. Returns the coordinates of the blocks reached, in order.
	 *
	 * @return list<int>
	 */
	private function castRays(bool $includeAir) : array{
		$blastResistances = RuntimeBlockStateRegistry::getInstance()->blastResistance;
		$subChunkExplorer = new SubChunkExplorer($this->world);

		$worldMinY = $this->world->getMinY();
		$worldMaxY = $this->world->getMaxY();
		$mRays = $this->rays - 1;
		$hits = [];
		$seen = [];
		for($i = 0; $i < $this->rays; ++$i){
			for($j = 0; $j < $this->rays; ++$j){
				for($k = 0; $k < $this->rays; ++$k){
					if($i !== 0 && $i !== $mRays && $j !== 0 && $j !== $mRays && $k !== 0 && $k !== $mRays){
						continue;
					}
					//this could be written as new Vector3(...)->normalize()->multiply(stepLen), but we're avoiding Vector3 for performance here
					[$shiftX, $shiftY, $shiftZ] = [$i / $mRays * 2 - 1, $j / $mRays * 2 - 1, $k / $mRays * 2 - 1];
					$len = sqrt($shiftX * $shiftX + $shiftY * $shiftY + $shiftZ * $shiftZ);
					[$shiftX, $shiftY, $shiftZ] = [($shiftX / $len) * $this->stepLen, ($shiftY / $len) * $this->stepLen, ($shiftZ / $len) * $this->stepLen];
					$pointerX = $this->source->x;
					$pointerY = $this->source->y;
					$pointerZ = $this->source->z;

					for($blastForce = $this->radius * (mt_rand(700, 1300) / 1000); $blastForce > 0; $blastForce -= $this->stepLen * 0.75){
						$x = (int) floor($pointerX);
						$y = (int) floor($pointerY);
						$z = (int) floor($pointerZ);

						$pointerX += $shiftX;
						$pointerY += $shiftY;
						$pointerZ += $shiftZ;

						if($y < $worldMinY || $y >= $worldMaxY || $subChunkExplorer->moveTo($x, $y, $z) === SubChunkExplorerStatus::INVALID){
							continue;
						}
						$subChunk = $subChunkExplorer->currentSubChunk ?? throw new AssumptionFailedError("SubChunkExplorer subchunk should not be null here");

						$state = $subChunk->getBlockStateId($x & SubChunk::COORD_MASK, $y & SubChunk::COORD_MASK, $z & SubChunk::COORD_MASK);
						$extra = $subChunk->getExtraBlockStateId($x & SubChunk::COORD_MASK, $y & SubChunk::COORD_MASK, $z & SubChunk::COORD_MASK);
						if($state !== Block::EMPTY_STATE_ID || $extra !== Block::EMPTY_STATE_ID){
							$blastResistance = $blastResistances[$state] ?? 0;
							if($state !== Block::EMPTY_STATE_ID && $blastResistance < 0){
								continue;
							}
							if($extra !== Block::EMPTY_STATE_ID){
								$blastResistance = max($blastResistance, $blastResistances[$extra] ?? 0);
							}
							$blastForce -= ($blastResistance / 5 + 0.3) * $this->stepLen;
						}elseif(!$includeAir){ //like in vanilla, air only weakens the ray over distance
							continue;
						}
						if($blastForce > 0 && !isset($seen[$hash = World::blockHash($x, $y, $z)])){
							$seen[$hash] = true;
							$hits[] = $x;
							$hits[] = $y;
							$hits[] = $z;
						}
					}
				}
			}
		}

		return $hits;
	}

	/**
	 * @return array{0: int, 1: string, 2: list<int>, 3?: int, 4?: string, 5?: list<int>}|null
	 */
	private function loadSection(int $chunkX, int $chunkY, int $chunkZ) : ?array{
		$subChunk = $this->world->getChunk($chunkX, $chunkZ)?->getSubChunk($chunkY);
		if($subChunk === null){
			return null;
		}
		$layers = $subChunk->getBlockLayersReadOnly();
		if(!isset($layers[0])){
			return [0, "", [$subChunk->getEmptyBlockId()]];
		}
		$data = [$layers[0]->getBitsPerBlock(), $layers[0]->getWordArray(), $layers[0]->getPalette()];
		return isset($layers[1]) ? [...$data, $layers[1]->getBitsPerBlock(), $layers[1]->getWordArray(), $layers[1]->getPalette()] : $data;
	}

	/**
	 * Executes the explosion's effects on the world. This includes destroying blocks (if any), harming and knocking back entities,
	 * and creating sounds and particles.
	 */
	public function explodeB() : bool{
		//TNT drops everything it breaks
		$yield = $this->what instanceof PrimedTNT ? 100 : min(100, (1 / $this->radius) * 100);

		if($this->what instanceof Entity){
			$ev = new EntityExplodeEvent($this->what, $this->source, $this->affectedBlocks, $yield, $this->fireIgnitions);

			$ev->call();
			if($ev->isCancelled()){
				return false;
			}

			$yield = $ev->getYield();
			$this->affectedBlocks = $ev->getBlockList();
			$this->fireIgnitions = $ev->getIgnitions();
		}elseif($this->what instanceof Block){
			$ev = new BlockExplodeEvent(
				$this->what,
				$this->source,
				$this->affectedBlocks,
				$yield,
				$this->fireIgnitions,
			);

			$ev->call();
			if($ev->isCancelled()){
				return false;
			}else{
				$yield = $ev->getYield();
				$this->affectedBlocks = $ev->getAffectedBlocks();
				$this->fireIgnitions = $ev->getIgnitions();
			}
		}

		$explosionSize = $this->radius * 2;
		$minX = (int) floor($this->source->x - $explosionSize - 1);
		$maxX = (int) ceil($this->source->x + $explosionSize + 1);
		$minY = (int) floor($this->source->y - $explosionSize - 1);
		$maxY = (int) ceil($this->source->y + $explosionSize + 1);
		$minZ = (int) floor($this->source->z - $explosionSize - 1);
		$maxZ = (int) ceil($this->source->z + $explosionSize + 1);

		$explosionBB = new AxisAlignedBB($minX, $minY, $minZ, $maxX, $maxY, $maxZ);

		$list = [];
		$distances = [];
		foreach($this->world->getNearbyEntities($explosionBB, $this->what instanceof Entity ? $this->what : null) as $entity){
			$distance = max(0, $entity->getPosition()->distance($this->source) - $entity->getSize()->getWidth() / 2) / $explosionSize;
			if($distance <= 1){
				$list[] = $entity;
				$distances[] = $distance;
			}
		}
		foreach($this->getExposures($list) as $k => $exposure){
			$entity = $list[$k];
			if($entity->isClosed()){ //by a plugin, during a previous iteration
				continue;
			}
			$impact = (1 - $distances[$k]) * $exposure;

			if($entity::class !== PrimedTNT::class){ //primed TNT ignores explosion damage
				$damage = (($impact * $impact + $impact) / 2) * 7 * $explosionSize + 1;

				if($this->what instanceof Entity){
					$ev = new EntityDamageByEntityEvent($this->what, $entity, EntityDamageEvent::CAUSE_ENTITY_EXPLOSION, $damage);
				}elseif($this->what instanceof Block){
					$ev = new EntityDamageByBlockEvent($this->what, $entity, EntityDamageEvent::CAUSE_BLOCK_EXPLOSION, $damage);
				}else{
					$ev = new EntityDamageEvent($entity, EntityDamageEvent::CAUSE_BLOCK_EXPLOSION, $damage);
				}

				$entity->attack($ev);
				if($entity instanceof Living){
					$impact *= 1 - ($entity->getAttributeMap()->get(Attribute::KNOCKBACK_RESISTANCE)?->getValue() ?? 0);
				}
			}
			if($impact > 0){
				$pos = $entity->getPosition();
				$x = $pos->x - $this->source->x;
				$y = $pos->y + $entity->getEyeHeight() - $this->source->y;
				$z = $pos->z - $this->source->z;
				$length = sqrt($x * $x + $y * $y + $z * $z);
				if($length > 0){
					$impact /= $length;
					$this->push($entity, $x * $impact, $y * $impact, $z * $impact);
				}
			}
		}

		$air = VanillaItems::AIR();
		$airBlock = VanillaBlocks::AIR();
		$fireBlock = VanillaBlocks::FIRE();

		/** @var array<int, array{Item, Vector3}> $drops the stack being filled for each item type */
		$drops = [];
		$dropLoot = $this->world->isGameRuleEnabled(GameRule::DO_TILE_DROPS);
		foreach($this->affectedBlocks as $hash => $block){
			$pos = $block->getPosition();
			if(!$this->world->isInWorld($pos->x, $pos->y, $pos->z)){
				continue;
			}
			if($block instanceof TNT){
				$block->ignite(mt_rand(10, 39)); //stays in place if TNT is disabled
			}else{
				if($dropLoot && mt_rand(0, 99) < $yield){
					foreach($block->getBreakInfo()->isExplosionHarvestable() ?
						$block->getDropsForCompatibleTool($air) :
						$block->getDrops($air)
					as $drop){
						$this->addDrop($drops, $drop, $pos);
					}
				}
				if(($t = $this->world->getTileAt($pos->x, $pos->y, $pos->z)) !== null){
					$t->onBlockDestroyed(); //needed to create drops for inventories
				}
				$targetBlock =
					isset($this->fireIgnitions[$hash]) &&
					$block->getSide(Facing::DOWN)->getSupportType(Facing::UP) === SupportType::FULL ?
						$fireBlock :
						$airBlock;

				$this->world->setBlockAt($pos->x, $pos->y, $pos->z, $targetBlock);
			}
		}

		foreach($drops as [$item, $pos]){
			$this->world->dropItem($pos, $item);
		}

		$source = $this->source->asVector3();
		$this->world->addParticle($source, new ExplosionParticle($this->radius));
		$this->world->addSound($source, new ExplodeSound());

		return true;
	}

	/**
	 * Drops are grouped in stacks of up to 16 items, like in vanilla. This also saves thousands of item entities.
	 *
	 * @param array<int, array{Item, Vector3}> $drops
	 */
	private function addDrop(array &$drops, Item $drop, Vector3 $pos) : void{
		if($drop->isNull()){
			return;
		}
		$type = $drop->getTypeId();
		if(isset($drops[$type])){
			[$stack, $stackPos] = $drops[$type];
			if($stack->getCount() + $drop->getCount() <= min(self::DROP_STACK_SIZE, $stack->getMaxStackSize()) && $stack->canStackWith($drop)){
				$stack->setCount($stack->getCount() + $drop->getCount());
				return;
			}
			$this->world->dropItem($stackPos, $stack);
		}
		$drops[$type] = [clone $drop, $pos->add(0.5, 0.5, 0.5)];
	}

	/**
	 * TNT and items tick at 20 Hz while they move: their next tick broadcasts the sum of all pushes. Doing it for every
	 * explosion would send a packet per pair of TNT.
	 */
	private function push(Entity $entity, float $x, float $y, float $z) : void{
		if($entity::class !== PrimedTNT::class && $entity::class !== ItemEntity::class){
			$entity->setMotion($entity->getMotion()->add($x, $y, $z));
			return;
		}
		if(EntityMotionEvent::hasHandlers()){
			$ev = new EntityMotionEvent($entity, $entity->getMotion()->add($x, $y, $z));
			$ev->call();
			if($ev->isCancelled()){
				return;
			}
		}
		$entity->addMotion($x, $y, $z);
		$entity->scheduleUpdate();
	}

	/**
	 * Returns the explosion exposure of each entity, used to calculate explosion impact.
	 *
	 * @param list<Entity> $entities
	 * @return list<float>
	 */
	private function getExposures(array $entities) : array{
		if($entities === []){
			return [];
		}
		if(!function_exists('blast_exposure') || $this->radius > 512){
			return array_map(fn(Entity $entity) => $this->getExposure($entity->getBoundingBox()), $entities);
		}
		$boxes = [];
		foreach($entities as $entity){
			$bb = $entity->getBoundingBox();
			$boxes[] = $bb->minX;
			$boxes[] = $bb->minY;
			$boxes[] = $bb->minZ;
			$boxes[] = $bb->maxX;
			$boxes[] = $bb->maxY;
			$boxes[] = $bb->maxZ;
		}
		return blast_exposure(
			$this->source->x, $this->source->y, $this->source->z, $this->world->getMinY(), $this->world->getMaxY(), $boxes,
			RuntimeBlockStateRegistry::getInstance()->collisionInfo, $this->loadSection(...),
			fn(int $x, int $y, int $z) => array_map(
				fn(AxisAlignedBB $bb) => [$bb->minX, $bb->minY, $bb->minZ, $bb->maxX, $bb->maxY, $bb->maxZ],
				$this->world->getBlockAt($x, $y, $z)->getCollisionBoxes()
			)
		);
	}

	/**
	 * Reference implementation of blast_exposure(), see native/blast.
	 */
	private function getExposure(AxisAlignedBB $bb) : float{
		$origin = $this->source->asVector3();
		$diffX = $bb->getXLength() * 2 + 1;
		$diffY = $bb->getYLength() * 2 + 1;
		$diffZ = $bb->getZLength() * 2 + 1;

		$xOffset = (1.0 - (floor($diffX) / $diffX)) / 2.0;
		$zOffset = (1.0 - (floor($diffZ) / $diffZ)) / 2.0;

		$checks = 0;
		$hits = 0;

		for($x = 0.0; $x <= 1.0; $x += 1.0 / $diffX){
			for($y = 0.0; $y <= 1.0; $y += 1.0 / $diffY){
				for($z = 0.0; $z <= 1.0; $z += 1.0 / $diffZ){
					$checks++;
					if(!$this->isBlocked($origin, new Vector3(
						self::lerp($x, $bb->minX, $bb->maxX) + $xOffset,
						self::lerp($y, $bb->minY, $bb->maxY),
						self::lerp($z, $bb->minZ, $bb->maxZ) + $zOffset
					))){
						$hits++;
					}
				}
			}
		}

		return $hits / $checks;
	}

	private function isBlocked(Vector3 $origin, Vector3 $point) : bool{
		if($origin->distanceSquared($point) <= 0){
			return false;
		}
		$collisionInfo = RuntimeBlockStateRegistry::getInstance()->collisionInfo;
		foreach(VoxelRayTrace::betweenPoints($origin, $point) as $pos){
			$x = (int) $pos->x;
			$y = (int) $pos->y;
			$z = (int) $pos->z;
			$state = $this->world->getBlockStateIdAt($x, $y, $z);
			$info = $state === null ? RuntimeBlockStateRegistry::COLLISION_NONE : $collisionInfo[$state] ?? RuntimeBlockStateRegistry::COLLISION_CUSTOM;
			if($info === RuntimeBlockStateRegistry::COLLISION_CUBE || (
				$info !== RuntimeBlockStateRegistry::COLLISION_NONE &&
				$this->world->getBlockAt($x, $y, $z)->calculateIntercept($origin, $point) !== null
			)){
				return true;
			}
		}
		return false;
	}

	/**
	 * Sets a chance between 0 and 1 of creating a fire.
	 * For example, if the chance is 1/3, then that amount of affected blocks will be ignited.
	 *
	 * @param float $fireChance 0 ... 1
	 */
	public function setFireChance(float $fireChance) : void{
		Utils::checkFloatNotInfOrNaN("fireChance", $fireChance);
		if($fireChance < 0.0 || $fireChance > 1.0){
			throw new \InvalidArgumentException("Fire chance must be a number between 0 and 1.");
		}
		$this->fireChance = $fireChance;
	}

	private static function lerp(float $scale, float $a, float $b) : float{
		return $a + $scale * ($b - $a);
	}
}
