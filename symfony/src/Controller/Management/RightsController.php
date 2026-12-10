<?php

namespace App\Controller\Management;

use App\Base\BaseController;
use App\Component\HttpFoundation\ArrayToXlsxResponse;
use App\Entity\Structure;
use App\Manager\RedCallRightsManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "RedCall rights": who can trigger the volunteers of my structures.
 *
 * Read-only on purpose: granting or removing rights goes through the support.
 * The page helps local managers check the list and send the support an
 * accurate request (selected people can be copied as one line).
 */
#[Route(path: "management/rights", name: "management_rights_")]
class RightsController extends BaseController
{
    private RedCallRightsManager $rightsManager;

    public function __construct(RedCallRightsManager $rightsManager)
    {
        $this->rightsManager = $rightsManager;
    }

    #[Route(name: "index", methods: ["GET"])]
    public function index()
    {
        return $this->render('management/rights/index.html.twig', [
            'overview' => $this->rightsManager->getOverview($this->getUser()),
            'email'    => getenv('MINUTIS_SUPPORT'),
        ]);
    }

    #[Route(path: "/{id}/triggerers", name: "triggerers", requirements: ["id" => "\d+"], methods: ["GET"])]
    #[IsGranted("STRUCTURE", subject: "structure")]
    public function triggerers(Structure $structure)
    {
        return $this->render('management/rights/triggerers.html.twig', [
            'structure' => $structure,
            'rows'      => $this->rightsManager->getTriggerers($structure),
        ]);
    }

    #[Route(path: "/{id}/triggerers/{userId}", name: "triggerer", requirements: ["id" => "\d+"], methods: ["GET"])]
    #[IsGranted("STRUCTURE", subject: "structure")]
    public function triggerer(Structure $structure, string $userId)
    {
        $row = $this->rightsManager->getTriggerer($structure, $userId);
        if (!$row) {
            throw $this->createNotFoundException();
        }

        return $this->render('management/rights/triggerer.html.twig', [
            'row' => $row,
        ]);
    }

    #[Route(path: "/{id}/download", name: "download", requirements: ["id" => "\d+"], methods: ["GET"])]
    #[IsGranted("STRUCTURE", subject: "structure")]
    public function download(Structure $structure, Request $request)
    {
        $directOnly = $request->query->getBoolean('direct');
        $rows       = $this->rightsManager->getTriggerersExport($structure, $directOnly);

        return new ArrayToXlsxResponse($rows, self::filename($directOnly ? 'declencheurs-directs' : 'declencheurs', $structure), [
            'nivol', 'nom', 'prenom', 'email', 'perimetre', 'volunteer_belongs_to', 'can_trigger',
            'derniere_connexion', 'dernier_declenchement',
        ]);
    }

    public static function filename(string $prefix, Structure $structure) : string
    {
        $clean = static function (string $value) : string {
            return trim(preg_replace('/[\/\\\\%"]+/', '-', $value), '-');
        };

        return sprintf('%s.%s.%s.xlsx', date('Y-m-d'), $clean($prefix), $clean($structure->getShortcut() ?: $structure->getName()));
    }
}
