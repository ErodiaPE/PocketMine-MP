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

namespace bench;

use pocketmine\event\block\BlockBreakEvent;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\Listener;
use pocketmine\event\player\PlayerMoveEvent;
use pocketmine\player\Player;
use pocketmine\plugin\PluginBase;
use pocketmine\scheduler\ClosureTask;
use function count;
use function file_put_contents;
use function hrtime;
use function json_encode;
use const JSON_THROW_ON_ERROR;

final class Probe extends PluginBase implements Listener{
	private int $moves = 0;
	private int $breaks = 0;
	private int $hits = 0;
	/** @var list<array{int|float, float, int, int, int, int}> */
	private array $samples = [];

	protected function onEnable() : void{
		$this->getServer()->getPluginManager()->registerEvents($this, $this);
		$this->getScheduler()->scheduleRepeatingTask(new ClosureTask(function() : void{
			$s = $this->getServer();
			if(count($s->getOnlinePlayers()) > 0){
				$this->samples[] = [hrtime(true), $s->getTickUsage(), $this->moves, $this->breaks, $this->hits, count($s->getOnlinePlayers())];
			}
		}), 1);
	}

	/** @priority MONITOR */
	public function move(PlayerMoveEvent $event) : void{
		++$this->moves;
	}

	/** @priority MONITOR */
	public function hit(EntityDamageByEntityEvent $event) : void{
		if($event->getDamager() instanceof Player && $event->getEntity() instanceof Player){
			++$this->hits;
		}
	}

	/** @priority MONITOR */
	public function mine(BlockBreakEvent $event) : void{
		++$this->breaks;
	}

	protected function onDisable() : void{
		file_put_contents($this->getDataFolder() . "samples.json", json_encode($this->samples, JSON_THROW_ON_ERROR));
	}
}
