<?php

namespace App\Entity;

use App\Contract\LockableInterface;
use Bundles\PasswordLoginBundle\Entity\AbstractUser;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: \App\Repository\UserRepository::class)]
#[ORM\ChangeTrackingPolicy('DEFERRED_EXPLICIT')]
#[ORM\HasLifecycleCallbacks]
class User extends AbstractUser implements LockableInterface
{
    #[ORM\Column(type: 'string', length: 10)]
    private $locale;

    #[ORM\Column(type: 'string', length: 32)]
    private $timezone;

    #[ORM\Column(type: 'boolean', options: ['default' => 0])]
    private $isRoot = false;

    /**
     * The Red Cross directory id (NIVOL) identifying this operator. Nullable:
     * pure email / Google / Annuaire users have no NIVOL. A User and a Volunteer
     * are related ONLY by sharing this value — there is no entity link.
     *
     * @var string|null
     */
    #[ORM\Column(type: 'string', length: 64, nullable: true, unique: true)]
    private $externalId;

    /**
     * @var string|null
     */
    #[ORM\Column(type: 'string', length: 80, nullable: true)]
    private $firstName;

    /**
     * @var string|null
     */
    #[ORM\Column(type: 'string', length: 80, nullable: true)]
    private $lastName;

    #[ORM\ManyToMany(targetEntity: \App\Entity\Structure::class, inversedBy: 'users')]
    #[ORM\OrderBy(['enabled' => 'DESC', 'externalId' => 'ASC'])]
    private $structures;

    /**
     * User is locked from syncing with the internal database.
     * This flag should NOT prevent user from authenticating.
     */
    #[ORM\Column(type: 'boolean', options: ['default' => 0])]
    private $locked = false;

    #[ORM\ManyToMany(targetEntity: Badge::class)]
    private $favoriteBadges;

    /**
     * Last authenticated request, refreshed at most once an hour (see
     * UserActivitySubscriber). Sessions are long-lived, so it is a better
     * "still around" signal than the last login.
     */
    #[ORM\Column(type: 'datetime', nullable: true)]
    private $lastSeenAt;

    /**
     * Last time this user sent a communication (SMS, call or email).
     */
    #[ORM\Column(type: 'datetime', nullable: true)]
    private $lastTriggeredAt;

    public function __construct()
    {
        parent::__construct();

        $this->structures     = new ArrayCollection();
        $this->favoriteBadges = new ArrayCollection();
    }

    public function getLocale() : ?string
    {
        return $this->locale;
    }

    public function setLocale(?string $locale) : self
    {
        $this->locale = $locale;

        return $this;
    }

    public function getTimezone() : string
    {
        return $this->timezone;
    }

    public function setTimezone(string $timezone)
    {
        $this->timezone = $timezone;

        return $this;
    }

    public function isRoot() : bool
    {
        return $this->isRoot;
    }

    public function setIsRoot(bool $isRoot) : User
    {
        $this->isRoot = $isRoot;

        return $this;
    }

    public function getFirstName() : ?string
    {
        return $this->firstName;
    }

    public function setFirstName(?string $firstName) : self
    {
        $this->firstName = $firstName;

        return $this;
    }

    public function getLastName() : ?string
    {
        return $this->lastName;
    }

    public function setLastName(?string $lastName) : self
    {
        $this->lastName = $lastName;

        return $this;
    }

    public function getStructuresAsList() : array
    {
        $structures = [];
        foreach ($this->getStructures() as $structure) {
            /** @var Structure $structure */
            $structures[$structure->getExternalId()] = $structure->getName();
        }

        return $structures;
    }

    public function getStructures(bool $onlyEnabled = true) : Collection
    {
        if ($onlyEnabled) {
            return $this->getEnabledStructures();
        }

        return $this->structures;
    }

    public function getExternalId() : ?string
    {
        return $this->externalId;
    }

    public function setExternalId(?string $externalId) : self
    {
        // Never store an empty string: a UNIQUE column allows many NULLs but
        // only one ''. Pure email/Annuaire users must collapse to NULL.
        $this->externalId = $externalId ?: null;

        return $this;
    }

    public function getEnabledStructures() : Collection
    {
        return $this->structures->filter(function (Structure $structure) {
            return $structure->isEnabled();
        });
    }

    public function getStructuresShortcuts() : array
    {
        $shortcuts = [];
        foreach ($this->getStructures() as $structure) {
            /** @var Structure $structure */
            if ($structure->getShortcut()) {
                $shortcuts[$structure->getId()] = $structure->getShortcut();
            }
        }

        return $shortcuts;
    }

    public function removeStructure(Structure $structure) : self
    {
        if ($this->structures->contains($structure)) {
            $this->structures->removeElement($structure);
        }

        return $this;
    }

    public function updateStructures(array $structures)
    {
        foreach ($structures as $structure) {
            $this->addStructure($structure);
        }
    }

    public function addStructure(Structure $structure) : self
    {
        if (!$this->structures->contains($structure)) {
            $this->structures[] = $structure;
        }

        return $this;
    }

    public function hasCommonStructure($structures) : bool
    {
        if ($this->isAdmin()) {
            return true;
        }

        foreach ($structures as $structure) {
            if ($this->coversStructure($structure)) {
                return true;
            }
        }

        return false;
    }

    public function hasStructure(Structure $structure) : bool
    {
        return $this->structures->contains($structure);
    }

    /**
     * Whether the given structure is inside the user's triggering scope: the
     * user is assigned to it directly, or to one of its ancestors. A user
     * assigned to a parent structure (e.g. a DT) manages and can trigger its
     * whole sub-tree, so access checks must accept descendants — hasStructure()
     * alone would deny volunteers of sub-structures the user legitimately
     * reaches.
     *
     * The walk mirrors VolunteerRepository::createAccessibleVolunteersQueryBuilder()
     * and StructureRepository::getDescendantStructures(): at most 5 ancestor
     * hops, and a disabled ancestor severs the chain.
     */
    public function coversStructure(Structure $structure) : bool
    {
        $mine    = $this->getStructures();
        $current = $structure;

        for ($depth = 0; $current && $depth <= 5; $depth++) {
            if ($mine->contains($current)) {
                return true;
            }

            $parent  = $current->getParentStructure();
            $current = ($parent && $parent->isEnabled()) ? $parent : null;
        }

        return false;
    }

    public function getCommonStructures($structures) : array
    {
        if ($this->isAdmin()) {
            usort($structures, function (Structure $a, Structure $b) {
                return $a->getDisplayName() <=> $b->getDisplayName();
            });

            return $structures;
        }

        $common = [];

        foreach ($structures as $structure) {
            if ($this->coversStructure($structure)) {
                $common[] = $structure;
            }
        }

        usort($common, function (Structure $a, Structure $b) {
            return $a->getDisplayName() <=> $b->getDisplayName();
        });

        return $common;
    }

    public function getMainStructure() : ?Structure
    {
        /** @var Structure|null $mainStructure */
        $mainStructure = null;
        $mainLevel     = null;
        $structures    = $this->getStructures();
        foreach ($structures as $structure) {
            /** @var Structure $structure */
            $level = count($structure->getAncestors());
            if ($mainStructure === null) {
                $mainStructure = $structure;
                $mainLevel     = $level;
            } elseif ($level < $mainLevel) {
                // Structure is higher in hierarchy (fewer ancestors)
                $mainStructure = $structure;
                $mainLevel     = $level;
            } elseif ($level === $mainLevel && strcasecmp($structure->getName() ?? '', $mainStructure->getName() ?? '') < 0) {
                // Same level, take the first alphabetically
                $mainStructure = $structure;
            }
        }

        return $mainStructure;
    }

    public function getLastSeenAt() : ?\DateTimeInterface
    {
        return $this->lastSeenAt;
    }

    public function setLastSeenAt(?\DateTimeInterface $lastSeenAt) : self
    {
        $this->lastSeenAt = $lastSeenAt;

        return $this;
    }

    public function getLastTriggeredAt() : ?\DateTimeInterface
    {
        return $this->lastTriggeredAt;
    }

    public function setLastTriggeredAt(?\DateTimeInterface $lastTriggeredAt) : self
    {
        $this->lastTriggeredAt = $lastTriggeredAt;

        return $this;
    }

    public function isLocked() : ?bool
    {
        return $this->locked;
    }

    public function setLocked(bool $locked) : self
    {
        $this->locked = $locked;

        return $this;
    }

    public function getDisplayName() : string
    {
        if ($this->firstName) {
            return sprintf('%s %s', $this->firstName, $this->lastName);
        }

        return $this->getUserIdentifier();
    }

    public function getRoles() : array
    {
        $roles = parent::getRoles();

        if ($this->isRoot) {
            $roles[] = 'ROLE_ROOT';
        }

        return $roles;
    }

    public function __clone()
    {
        $this->structures = clone $this->structures;
    }

    public function getSortedFavoriteBadges() : array
    {
        $badges = $this->getFavoriteBadges()->toArray();

        usort($badges, [Badge::class, 'sortBadges']);

        return $badges;
    }

    /**
     * @return Collection<int, Badge>
     */
    public function getFavoriteBadges() : Collection
    {
        return $this->favoriteBadges;
    }

    public function addFavoriteBadge(Badge $favoriteBadge) : self
    {
        if (!$this->favoriteBadges->contains($favoriteBadge)) {
            $this->favoriteBadges[] = $favoriteBadge;
        }

        return $this;
    }

    public function removeFavoriteBadge(Badge $favoriteBadge) : self
    {
        $this->favoriteBadges->removeElement($favoriteBadge);

        return $this;
    }
}