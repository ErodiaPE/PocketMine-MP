<?php

declare(strict_types=1);

namespace bench;

use pocketmine\event\block\BlockBreakEvent;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\Listener;
use pocketmine\event\player\PlayerMoveEvent;
use pocketmine\player\Player;
use pocketmine\plugin\PluginBase;
use pocketmine\scheduler\ClosureTask;

final class Probe extends PluginBase implements Listener{
	private int $moves = 0;
	private int $breaks = 0;
	private int $hits = 0;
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
