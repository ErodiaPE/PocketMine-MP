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

namespace pocketmine\world\map;

use pocketmine\color\Color;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\protocol\ClientboundMapItemDataPacket;
use pocketmine\network\mcpe\protocol\types\BlockPosition;
use pocketmine\network\mcpe\protocol\types\MapDecoration;
use pocketmine\network\mcpe\protocol\types\MapImage;
use pocketmine\network\mcpe\protocol\types\MapTrackedObject;
use pocketmine\world\Dimension;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\SubChunk;
use function floor;
use function max;
use function min;
use function str_repeat;
use function strlen;
use function substr;
use function unpack;

final class MapData{

	public const SIZE = 128;
	private const HALF_SIZE = self::SIZE >> 1;
	private const PIXEL_BYTES = 4;
	private const IMAGE_BYTES = self::SIZE * self::SIZE * self::PIXEL_BYTES;
	private const FORMAT_VERSION = 1;

	private static int $nextRevision = 0;
	private int $revision;
	private ?int $previousRevision = null;
	private bool $dirty = false;
	private int $updateX = 0;
	private int $updateZ = 0;
	private ?MapImage $fullImage = null;
	private ?MapImage $lastUpdate = null;

	private function __construct(
		public readonly int $id,
		public readonly string $world,
		public readonly Dimension $dimension,
		public readonly int $centerX,
		public readonly int $centerZ,
		public readonly bool $locator,
		private string $pixels
	){
		if(
			$id <= 0 || $world === "" || strlen($pixels) !== self::IMAGE_BYTES ||
			($centerX & (self::SIZE - 1)) !== 0 || ($centerZ & (self::SIZE - 1)) !== 0
		){
			throw new \InvalidArgumentException("Invalid map data");
		}
		$this->revision = ++self::$nextRevision;
	}

	public static function create(int $id, string $world, Dimension $dimension, int $x, int $z, bool $locator) : self{
		return new self(
			$id,
			$world,
			$dimension,
			($x + self::HALF_SIZE) & -self::SIZE,
			($z + self::HALF_SIZE) & -self::SIZE,
			$locator,
			str_repeat("\x00", self::IMAGE_BYTES)
		);
	}

	public static function fromNbt(CompoundTag $nbt) : self{
		if($nbt->getInt("version") !== self::FORMAT_VERSION){
			throw new \InvalidArgumentException("Unsupported map data version");
		}
		return new self(
			$nbt->getLong("id"),
			$nbt->getString("world"),
			Dimension::from($nbt->getByte("dimension")),
			$nbt->getInt("centerX"),
			$nbt->getInt("centerZ"),
			$nbt->getByte("locator") !== 0,
			$nbt->getByteArray("pixels")
		);
	}

	public function toNbt() : CompoundTag{
		return CompoundTag::create()
			->setInt("version", self::FORMAT_VERSION)
			->setLong("id", $this->id)
			->setString("world", $this->world)
			->setByte("dimension", $this->dimension->value)
			->setInt("centerX", $this->centerX)
			->setInt("centerZ", $this->centerZ)
			->setByte("locator", $this->locator ? 1 : 0)
			->setByteArray("pixels", $this->pixels);
	}

	public function getRevision() : int{ return $this->revision; }

	public function isDirty() : bool{ return $this->dirty; }

	public function markSaved() : void{ $this->dirty = false; }

	public function coversChunk(int $chunkX, int $chunkZ) : bool{
		$x = ($chunkX << Chunk::COORD_BIT_SIZE) - $this->centerX + self::HALF_SIZE;
		$z = ($chunkZ << Chunk::COORD_BIT_SIZE) - $this->centerZ + self::HALF_SIZE;
		return $x >= 0 && $x < self::SIZE && $z >= 0 && $z < self::SIZE;
	}

	public function sampleChunk(Chunk $chunk, int $chunkX, int $chunkZ) : void{
		if(!$chunk->isPopulated() || !$this->coversChunk($chunkX, $chunkZ)){
			return;
		}

		$pixelX = ($chunkX << Chunk::COORD_BIT_SIZE) - $this->centerX + self::HALF_SIZE;
		$pixelZ = ($chunkZ << Chunk::COORD_BIT_SIZE) - $this->centerZ + self::HALF_SIZE;
		$minSubChunk = $this->dimension->getMinY() >> SubChunk::COORD_BIT_SIZE;
		$maxSubChunk = ($this->dimension->getMaxY() - 1) >> SubChunk::COORD_BIT_SIZE;
		$changed = false;
		for($z = 0; $z < Chunk::EDGE_LENGTH; ++$z){
			for($x = 0; $x < Chunk::EDGE_LENGTH; ++$x){
				$y = $chunk->getHighestBlockAtInRange($x, $z, $minSubChunk, $maxSubChunk);
				$pixel = $y !== null ? MapPalette::sample($chunk, $x, $y, $z, $this->dimension->getMinY()) : "\x00\x00\x00\x00";
				$offset = (($pixelZ + $z) * self::SIZE + $pixelX + $x) * self::PIXEL_BYTES;
				if(substr($this->pixels, $offset, self::PIXEL_BYTES) !== $pixel){
					for($i = 0; $i < self::PIXEL_BYTES; ++$i){
						$this->pixels[$offset + $i] = $pixel[$i];
					}
					$changed = true;
				}
			}
		}
		if($changed){
			$this->dirty = true;
			$this->previousRevision = $this->revision;
			$this->revision = ++self::$nextRevision;
			$this->updateX = $pixelX;
			$this->updateZ = $pixelZ;
			$this->fullImage = null;
			$this->lastUpdate = null;
		}
	}

	private function image(int $x, int $z, int $size) : MapImage{
		$pixels = [];
		$palette = [];
		for($row = $z; $row < $z + $size; ++$row){
			$offset = ($row * self::SIZE + $x) * self::PIXEL_BYTES;
			$colors = unpack("N*", substr($this->pixels, $offset, $size * self::PIXEL_BYTES));
			if($colors === false){
				throw new \LogicException("Invalid map pixel buffer");
			}
			$line = [];
			foreach($colors as $rgba){
				$line[] = $palette[$rgba] ??= Color::fromRGBA($rgba);
			}
			$pixels[] = $line;
		}
		return new MapImage($pixels);
	}

	/** @return array{int, int, int, int}|null */
	public function marker(float $x, float $z, float $yaw) : ?array{
		if(!$this->locator){
			return null;
		}
		$mapX = (int) floor(($x - $this->centerX) * 2);
		$mapZ = (int) floor(($z - $this->centerZ) * 2);
		$rotation = (int) floor($yaw * 16 / 360 + 0.5) & 0x0f;
		if($mapX < -128 || $mapX > 127 || $mapZ < -128 || $mapZ > 127){
			// A white dot marks a player outside the mapped area.
			return [6, 0, max(-128, min(127, $mapX)) & 0xff, max(-128, min(127, $mapZ)) & 0xff];
		}
		return [0, $rotation, $mapX & 0xff, $mapZ & 0xff];
	}

	/** @param array{int, int, int, int}|null $marker */
	public function createPacket(?int $knownRevision, ?array $marker, int $actorId) : ClientboundMapItemDataPacket{
		$packet = new ClientboundMapItemDataPacket();
		$packet->mapId = $this->id;
		$packet->dimensionId = $this->dimension->value;
		$packet->origin = new BlockPosition($this->centerX, 0, $this->centerZ);
		$packet->scale = 0;
		$packet->decorations = [];
		$packet->trackedEntities = [];
		if($marker !== null){
			[$icon, $rotation, $x, $z] = $marker;
			$packet->decorations[] = new MapDecoration($icon, $rotation, $x, $z, "", new Color(255, 255, 255));
			$tracked = new MapTrackedObject();
			$tracked->type = MapTrackedObject::TYPE_ENTITY;
			$tracked->actorUniqueId = $actorId;
			$packet->trackedEntities[] = $tracked;
		}
		if($knownRevision !== null && $knownRevision === $this->previousRevision){
			$packet->xOffset = $this->updateX;
			$packet->yOffset = $this->updateZ;
			$packet->colors = $this->lastUpdate ??= $this->image($this->updateX, $this->updateZ, Chunk::EDGE_LENGTH);
		}elseif($knownRevision !== $this->revision){
			$packet->xOffset = 0;
			$packet->yOffset = 0;
			$packet->colors = $this->fullImage ??= $this->image(0, 0, self::SIZE);
		}
		return $packet;
	}
}
