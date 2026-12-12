<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Fixtures\Entity\CollectionReplaceTest;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * An article whose labels can be set the two usual ways: by replacing the
 * collection, which makes Doctrine delete every join row and insert them all
 * again, or by changing the loaded collection in place.
 */
#[ORM\Entity]
#[ORM\Table(name: 'article')]
class Article
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    /** @var Collection<int, Label> */
    #[ORM\ManyToMany(targetEntity: Label::class)]
    #[ORM\JoinTable(name: 'article_label')]
    private Collection $labels;

    public function __construct()
    {
        $this->labels = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * @return Collection<int, Label>
     */
    public function getLabels(): Collection
    {
        return $this->labels;
    }

    /**
     * @param list<Label> $labels
     */
    public function replaceLabels(array $labels): void
    {
        $this->labels = new ArrayCollection($labels);
    }

    /**
     * @param list<Label> $labels
     */
    public function clearAndAddLabels(array $labels): void
    {
        $this->labels->clear();
        foreach ($labels as $label) {
            $this->labels->add($label);
        }
    }

    /**
     * @param list<Label> $labels
     */
    public function syncLabels(array $labels): void
    {
        foreach ($this->labels as $label) {
            if (!in_array($label, $labels, true)) {
                $this->labels->removeElement($label);
            }
        }

        foreach ($labels as $label) {
            if (!$this->labels->contains($label)) {
                $this->labels->add($label);
            }
        }
    }
}
