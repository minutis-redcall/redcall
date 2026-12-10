<?php

namespace App\Manager;

use App\Entity\Structure;
use App\Entity\User;
use App\Entity\Volunteer;
use App\Entity\VolunteerList;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Read-only view of "who can trigger the volunteers of my structures".
 *
 * user_structure is a materialized snapshot: a user granted a DT also holds
 * every UL below it. To show a readable scope, a user's structures are
 * collapsed to their "top" ones (those whose parent is not in the set), and
 * a user is "direct" on a structure when it is one of those tops, otherwise
 * they reach it "via" the top it descends from.
 *
 * Changing rights is not done here: it goes through the support.
 */
class RedCallRightsManager
{
    private EntityManagerInterface $em;

    public function __construct(EntityManagerInterface $em)
    {
        $this->em = $em;
    }

    /**
     * The enabled structures of $me, sorted by name, each with its number of
     * enabled volunteers and of trusted users able to trigger it.
     *
     * @return array<int, array{structure: Structure, volunteers: int, triggerers: int, direct: int}>
     */
    public function getOverview(User $me) : array
    {
        $structures = $me->getStructures()->toArray();
        usort($structures, static function (Structure $a, Structure $b) {
            return strcasecmp($a->getName(), $b->getName());
        });

        if (!$structures) {
            return [];
        }

        $ids = array_map(static function (Structure $structure) {
            return $structure->getId();
        }, $structures);

        $volunteers = $this->countBy(
            'SELECT s.id AS id, COUNT(v.id) AS n FROM App\Entity\Structure s JOIN s.volunteers v
             WHERE s.id IN (:ids) AND v.enabled = true GROUP BY s.id',
            $ids
        );

        $triggerers = $this->countBy(
            'SELECT s.id AS id, COUNT(u.id) AS n FROM App\Entity\User u JOIN u.structures s
             WHERE s.id IN (:ids) AND u.isTrusted = true GROUP BY s.id',
            $ids
        );

        // Direct: the user does not also hold the parent structure (otherwise
        // the access is inherited from it), same rule as getTriggerers().
        $direct = $this->countBy(
            'SELECT s.id AS id, COUNT(u.id) AS n FROM App\Entity\User u JOIN u.structures s LEFT JOIN s.parentStructure p
             WHERE s.id IN (:ids) AND u.isTrusted = true
             AND (p.id IS NULL OR p.id NOT IN (SELECT p2.id FROM App\Entity\User u2 JOIN u2.structures p2 WHERE u2.id = u.id))
             GROUP BY s.id',
            $ids
        );

        $overview = [];
        foreach ($structures as $structure) {
            $overview[] = [
                'structure'  => $structure,
                'volunteers' => $volunteers[$structure->getId()] ?? 0,
                'triggerers' => $triggerers[$structure->getId()] ?? 0,
                'direct'     => $direct[$structure->getId()] ?? 0,
            ];
        }

        return $overview;
    }

    /**
     * The trusted users able to trigger $structure, sorted by last name.
     *
     * @return array<int, array{
     *     userId: string,
     *     volunteerId: int|null,
     *     externalId: string|null,
     *     lastName: string|null,
     *     firstName: string|null,
     *     email: string|null,
     *     direct: bool,
     *     via: Structure|null,
     *     volunteerBelongsTo: string[],
     *     canTrigger: string[],
     *     canTriggerTops: Structure[],
     *     belongsTo: Structure[],
     *     lastSeenAt: \DateTimeInterface|null,
     *     lastTriggeredAt: \DateTimeInterface|null,
     *     admin: bool
     * }>
     */
    public function getTriggerers(Structure $structure) : array
    {
        $userIds = $this->em->createQuery(
            'SELECT u.id FROM App\Entity\User u JOIN u.structures s WHERE s.id = :id AND u.isTrusted = true'
        )->setParameter('id', $structure->getId())->getSingleColumnResult();

        if (!$userIds) {
            return [];
        }

        /** @var User[] $users */
        $users = $this->em->createQuery(
            'SELECT u, s FROM App\Entity\User u LEFT JOIN u.structures s WHERE u.id IN (:ids)'
        )->setParameter('ids', $userIds)->getResult();

        $volunteers = $this->getVolunteersByExternalId($users);

        $rows = [];
        foreach ($users as $user) {
            $volunteer = $volunteers[$user->getExternalId()] ?? null;
            $tops      = $this->getTopStructures($user->getStructures()->toArray());
            $via       = $this->findVia($structure, $tops);

            $rows[] = [
                'userId'             => $user->getId(),
                'volunteerId'        => $volunteer ? $volunteer->getId() : null,
                'externalId'         => $user->getExternalId(),
                'lastName'           => $user->getLastName() ?: ($volunteer ? $volunteer->getLastName() : null),
                'firstName'          => $user->getFirstName() ?: ($volunteer ? $volunteer->getFirstName() : null),
                'email'              => ($volunteer ? $volunteer->getEmail() : null) ?: $user->getUserIdentifier(),
                'direct'             => null === $via,
                'via'                => $via,
                'volunteerBelongsTo' => $volunteer ? $this->labels($this->getVolunteerStructures($volunteer)) : [],
                'canTrigger'         => $this->labels($tops),
                'canTriggerTops'     => $tops,
                'belongsTo'          => $volunteer ? $this->getVolunteerStructures($volunteer) : [],
                'lastSeenAt'         => $user->getLastSeenAt(),
                'lastTriggeredAt'    => $user->getLastTriggeredAt(),
                'admin'              => $user->isAdmin(),
            ];
        }

        usort($rows, static function (array $a, array $b) {
            return strcasecmp((string) $a['lastName'], (string) $b['lastName'])
                   ?: strcasecmp((string) $a['firstName'], (string) $b['firstName']);
        });

        return $rows;
    }

    /**
     * One row of {@see getTriggerers()}, or null when that user cannot
     * trigger $structure (so the caller cannot peek at anyone else).
     */
    public function getTriggerer(Structure $structure, string $userId) : ?array
    {
        foreach ($this->getTriggerers($structure) as $row) {
            if ($row['userId'] === $userId) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Flat rows for the spreadsheet export, French headers. $directOnly
     * leaves out the people whose access is inherited from a parent.
     *
     * @return array<int, array<string, string>>
     */
    public function getTriggerersExport(Structure $structure, bool $directOnly = false) : array
    {
        $rows = [];
        foreach ($this->getTriggerers($structure) as $row) {
            if ($directOnly && !$row['direct']) {
                continue;
            }
            $rows[] = [
                'nivol'                => (string) $row['externalId'],
                'nom'                  => (string) $row['lastName'],
                'prenom'               => (string) $row['firstName'],
                'email'                => (string) $row['email'],
                'perimetre'            => $row['direct'] ? 'direct' : sprintf('via %s', $this->label($row['via'])),
                'volunteer_belongs_to' => implode(', ', $row['volunteerBelongsTo']),
                'can_trigger'          => implode(', ', $row['canTrigger']),
                'derniere_connexion'   => $row['lastSeenAt'] ? $row['lastSeenAt']->format('Y-m-d H:i') : '',
                'dernier_declenchement' => $row['lastTriggeredAt'] ? $row['lastTriggeredAt']->format('Y-m-d H:i') : '',
            ];
        }

        return $rows;
    }

    /**
     * Every volunteer of $structure (disabled ones included, flagged), for
     * local managers to compare with the national directory.
     *
     * @return array<int, array<string, string>>
     */
    public function getVolunteersExport(Structure $structure) : array
    {
        /** @var Volunteer[] $volunteers */
        $volunteers = $this->em->createQuery(
            'SELECT v, s FROM App\Entity\Volunteer v LEFT JOIN v.structures s
             WHERE v.id IN (SELECT v2.id FROM App\Entity\Volunteer v2 JOIN v2.structures s2 WHERE s2.id = :id)
             ORDER BY v.lastName, v.firstName'
        )->setParameter('id', $structure->getId())->getResult();

        return $this->buildVolunteerRows($volunteers);
    }

    /**
     * Every volunteer of a volunteer list, same columns as the structure
     * export, so local managers can share the list.
     *
     * @return array<int, array<string, string>>
     */
    public function getVolunteerListExport(VolunteerList $list) : array
    {
        /** @var Volunteer[] $volunteers */
        $volunteers = $this->em->createQuery(
            'SELECT v, s FROM App\Entity\Volunteer v LEFT JOIN v.structures s
             WHERE v.id IN (SELECT v2.id FROM App\Entity\VolunteerList l JOIN l.volunteers v2 WHERE l.id = :id)
             ORDER BY v.lastName, v.firstName'
        )->setParameter('id', $list->getId())->getResult();

        return $this->buildVolunteerRows($volunteers);
    }

    /**
     * @param Volunteer[] $volunteers
     *
     * @return array<int, array<string, string>>
     */
    private function buildVolunteerRows(array $volunteers) : array
    {
        $externalIds = array_values(array_filter(array_map(static function (Volunteer $volunteer) {
            return $volunteer->getExternalId();
        }, $volunteers)));

        $users = [];
        if ($externalIds) {
            /** @var User[] $found */
            $found = $this->em->createQuery(
                'SELECT u, s FROM App\Entity\User u LEFT JOIN u.structures s
                 WHERE u.externalId IN (:ids) AND u.isTrusted = true'
            )->setParameter('ids', $externalIds)->getResult();
            foreach ($found as $user) {
                $users[$user->getExternalId()] = $user;
            }
        }

        $rows = [];
        foreach ($volunteers as $volunteer) {
            $user = $users[$volunteer->getExternalId()] ?? null;
            $tops = $user ? $this->getTopStructures($user->getStructures()->toArray()) : [];

            $rows[] = [
                'nivol'                => (string) $volunteer->getExternalId(),
                'nom'                  => (string) $volunteer->getLastName(),
                'prenom'               => (string) $volunteer->getFirstName(),
                'telephone'            => (string) $volunteer->getPhoneNumber(),
                'email'                => (string) $volunteer->getEmail(),
                'actif'                => $volunteer->isEnabled() ? 'oui' : 'non',
                'volunteer_belongs_to' => implode(', ', $this->labels($this->getVolunteerStructures($volunteer))),
                'redcall_user'         => $tops ? 'oui' : 'non',
                'can_trigger'          => implode(', ', $this->labels($tops)),
            ];
        }

        return $rows;
    }

    /**
     * Keeps only the structures whose parent is not itself in the set.
     *
     * @param Structure[] $structures
     *
     * @return Structure[]
     */
    public function getTopStructures(array $structures) : array
    {
        $ids = [];
        foreach ($structures as $structure) {
            $ids[$structure->getId()] = true;
        }

        $tops = array_filter($structures, static function (Structure $structure) use ($ids) {
            $parent = $structure->getParentStructure();

            return !$parent || !isset($ids[$parent->getId()]);
        });

        usort($tops, static function (Structure $a, Structure $b) {
            return strcasecmp((string) $a->getShortcut() ?: $a->getName(), (string) $b->getShortcut() ?: $b->getName());
        });

        return array_values($tops);
    }

    /**
     * Every structure a volunteer is attached to, parents first.
     *
     * Unlike user rights, volunteer attachments are not materialized: a
     * volunteer on "DT 75" and "UL Paris IV" is attached to both on purpose,
     * so nothing is collapsed here.
     *
     * @return Structure[]
     */
    private function getVolunteerStructures(Volunteer $volunteer) : array
    {
        $structures = $volunteer->getStructures()->toArray();
        usort($structures, static function (Structure $a, Structure $b) {
            return count($a->getAncestors()) <=> count($b->getAncestors())
                   ?: strcasecmp((string) $a->getName(), (string) $b->getName());
        });

        return $structures;
    }

    /**
     * @param Structure[] $structures
     *
     * @return string[]
     */
    private function labels(array $structures) : array
    {
        return array_map([$this, 'label'], $structures);
    }

    private function label(?Structure $structure) : string
    {
        if (!$structure) {
            return '';
        }

        return $structure->getShortcut() ?: $structure->getName();
    }

    /**
     * Null when $structure is one of $tops (direct access), otherwise the
     * closest ancestor of $structure among $tops.
     *
     * @param Structure[] $tops
     */
    private function findVia(Structure $structure, array $tops) : ?Structure
    {
        $topIds = [];
        foreach ($tops as $top) {
            $topIds[$top->getId()] = $top;
        }

        if (isset($topIds[$structure->getId()])) {
            return null;
        }

        $current = $structure->getParentStructure();
        for ($depth = 0; $current && $depth <= 5; $depth++) {
            if (isset($topIds[$current->getId()])) {
                return $current;
            }
            $current = $current->getParentStructure();
        }

        // Inconsistent snapshot (the structure is held but no top covers it):
        // call it direct rather than inventing an ancestor.
        return null;
    }

    /**
     * @param User[] $users
     *
     * @return array<string, Volunteer>
     */
    private function getVolunteersByExternalId(array $users) : array
    {
        $externalIds = array_values(array_filter(array_map(static function (User $user) {
            return $user->getExternalId();
        }, $users)));

        if (!$externalIds) {
            return [];
        }

        /** @var Volunteer[] $volunteers */
        $volunteers = $this->em->createQuery(
            'SELECT v, s FROM App\Entity\Volunteer v LEFT JOIN v.structures s WHERE v.externalId IN (:ids)'
        )->setParameter('ids', $externalIds)->getResult();

        $map = [];
        foreach ($volunteers as $volunteer) {
            $map[$volunteer->getExternalId()] = $volunteer;
        }

        return $map;
    }

    /**
     * @return array<int, int>
     */
    private function countBy(string $dql, array $ids) : array
    {
        $map = [];
        foreach ($this->em->createQuery($dql)->setParameter('ids', $ids)->getArrayResult() as $row) {
            $map[(int) $row['id']] = (int) $row['n'];
        }

        return $map;
    }
}
