<?php

namespace App\Controller\Management\Structure;

use App\Base\BaseController;
use App\Component\HttpFoundation\ArrayToXlsxResponse;
use App\Controller\Management\RightsController;
use App\Entity\Structure;
use App\Entity\Volunteer;
use App\Entity\VolunteerList;
use App\Form\Type\VolunteerListType;
use App\Form\Type\VolunteerWidgetType;
use App\Manager\AudienceManager;
use App\Manager\RedCallRightsManager;
use App\Manager\VolunteerListManager;
use App\Manager\VolunteerManager;
use App\Model\Csrf;
use App\Security\Helper\Security;
use Bundles\PaginationBundle\Manager\PaginationManager;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route(path: "management/structures/volunteer-lists", name: "management_structures_volunteer_lists_")]
class VolunteerListController extends BaseController
{
    /**
     * @var AudienceManager
     */
    private $audienceManager;

    /**
     * @var VolunteerManager
     */
    private $volunteerManager;

    /**
     * @var VolunteerListManager
     */
    private $volunteerListManager;

    /**
     * @var PaginationManager
     */
    private $paginationManager;

    /**
     * @var Security
     */
    private $security;

    public function __construct(AudienceManager $audienceManager,
        VolunteerManager $volunteerManager,
        VolunteerListManager $volunteerListManager,
        PaginationManager $paginationManager,
        Security $security)
    {
        $this->audienceManager      = $audienceManager;
        $this->volunteerManager     = $volunteerManager;
        $this->volunteerListManager = $volunteerListManager;
        $this->paginationManager    = $paginationManager;
        $this->security             = $security;
    }


    #[Route("/", name: "home")]
    public function homeAction()
    {
        return $this->render('management/structures/volunteer_list/home.html.twig');
    }

    #[Route("/{structureId}/", name: "index")]
    #[IsGranted("STRUCTURE", subject: "structure")]
    public function indexAction(#[MapEntity(expr: "repository.find(structureId)")] Structure $structure)
    {
        return $this->render('management/structures/volunteer_list/index.html.twig', [
            'structure' => $structure,
        ]);
    }

    #[Route("/{structureId}/create/{volunteerListId}", name: "create", defaults: ["volunteerListId" => null])]
    #[IsGranted("STRUCTURE", subject: "structure")]
    public function createAction(
        #[MapEntity(expr: "repository.find(structureId)")] Structure $structure,
        Request $request,
        #[MapEntity(expr: "repository.findOneById(volunteerListId)")] ?VolunteerList $volunteerList = null)
    {
        if ($volunteerList) {
            $this->assertListBelongsToStructure($volunteerList, $structure);
        }

        $volunteerList = $volunteerList ?? new VolunteerList();
        $volunteerList->setStructure($structure);
        $volunteerList->setAudience([
            'volunteers' => array_map(function (Volunteer $volunteer) {
                return $volunteer->getId();
            }, $volunteerList->getVolunteers()->toArray()),
        ]);

        $form = $this
            ->createForm(VolunteerListType::class, $volunteerList ?? new VolunteerList())
            ->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $classification = $this->audienceManager->classifyAudience($form->get('audience')->getData());
            $volunteers     = $this->volunteerManager->getVolunteerList($classification->getReachable());

            $volunteerList->getVolunteers()->clear();
            foreach ($volunteers as $volunteer) {
                $volunteerList->addVolunteer($volunteer);
            }

            $this->volunteerListManager->save($volunteerList);

            return $this->redirectToRoute('management_structures_volunteer_lists_index', [
                'structureId' => $structure->getId(),
            ]);
        }

        return $this->render('management/structures/volunteer_list/create.html.twig', [
            'structure' => $structure,
            'list'      => $volunteerList,
            'form'      => $form->createView(),
        ]);
    }

    #[Route("/{structureId}/cards/{volunteerListId}", name: "cards")]
    #[IsGranted("STRUCTURE", subject: "structure")]
    public function cardsAction(
        Request $request,
        #[MapEntity(expr: "repository.find(structureId)")] Structure $structure,
        #[MapEntity(expr: "repository.findOneById(volunteerListId)")] ?VolunteerList $volunteerList = null)
    {
        $volunteerList = $this->assertListBelongsToStructure($volunteerList, $structure);

        $add = $this->createAddVolunteerForm($request);
        if ($add->isSubmitted() && $add->isValid()) {
            $volunteer = $this->volunteerManager->findOneByExternalId($add->get('externalId')->getData());

            // Out-of-perimeter volunteers are ignored like unknown NIVOLs, so
            // the form can neither leak their identity nor confirm they exist.
            if ($volunteer && $this->isGranted('VOLUNTEER', $volunteer)) {
                $volunteerList->addVolunteer($volunteer);
                $this->volunteerListManager->save($volunteerList);
            }

            return $this->redirectToRoute('management_structures_volunteer_lists_cards', [
                'structureId'     => $structure->getId(),
                'volunteerListId' => $volunteerList->getId(),
            ]);
        }

        $search = $this->createSearchForm($request, $volunteerList);

        $criteria     = null;
        $hideDisabled = true;
        $filterUsers  = false;
        $filterLocked = false;
        $structures   = [];
        if ($search->isSubmitted() && $search->isValid()) {
            $criteria     = $search->get('criteria')->getData();
            $hideDisabled = $search->get('only_enabled')->getData();
            $filterUsers  = $search->get('only_users')->getData();
            $filterLocked = $search->get('only_locked')->getData();
            $structures   = $search->get('structures')->getData();
        }

        $queryBuilder = $this->volunteerManager->getVolunteersFromList(
            $volunteerList,
            $criteria,
            $hideDisabled,
            $filterUsers,
            $filterLocked,
            $structures
        );

        return $this->render('management/structures/volunteer_list/cards.html.twig', [
            'list'       => $volunteerList,
            'structure'  => $structure,
            'volunteers' => $this->paginationManager->getPager($queryBuilder),
            'search'     => $search->createView(),
            'add'        => $add->createView(),
        ]);
    }

    #[Route("/{structureId}/download/{volunteerListId}", name: "download", methods: ["GET"])]
    #[IsGranted("STRUCTURE", subject: "structure")]
    public function downloadAction(
        #[MapEntity(expr: "repository.find(structureId)")] Structure $structure,
        #[MapEntity(expr: "repository.findOneById(volunteerListId)")] ?VolunteerList $volunteerList,
        RedCallRightsManager $rightsManager)
    {
        $volunteerList = $this->assertListBelongsToStructure($volunteerList, $structure);

        return new ArrayToXlsxResponse(
            $rightsManager->getVolunteerListExport($volunteerList),
            RightsController::filename('liste-'.$volunteerList->getName(), $structure),
            ['nivol', 'nom', 'prenom', 'telephone', 'email', 'actif', 'volunteer_belongs_to', 'redcall_user', 'can_trigger']
        );
    }

    #[Route("/{structureId}/remove-one-volunteer/{csrf}/{volunteerListId}/{volunteerId}", name: "delete_one_volunteer")]
    #[IsGranted("STRUCTURE", subject: "structure")]
    public function deleteOneVolunteerAction(
        #[MapEntity(expr: "repository.find(structureId)")] Structure $structure,
        #[MapEntity(expr: "repository.findOneById(volunteerListId)")] VolunteerList $volunteerList,
        #[MapEntity(expr: "repository.findOneById(volunteerId)")] Volunteer $volunteer,
        Csrf $csrf)
    {
        $this->assertListBelongsToStructure($volunteerList, $structure);

        $volunteerList->removeVolunteer($volunteer);
        $this->volunteerListManager->save($volunteerList);

        return $this->redirectToRoute('management_structures_volunteer_lists_cards', [
            'structureId'     => $volunteerList->getStructure()->getId(),
            'volunteerListId' => $volunteerList->getId(),
        ]);
    }

    #[Route("/{structureId}/remove/{csrf}/{volunteerListId}", name: "delete")]
    #[IsGranted("STRUCTURE", subject: "structure")]
    public function deleteAction(
        #[MapEntity(expr: "repository.find(structureId)")] Structure $structure,
        #[MapEntity(expr: "repository.findOneById(volunteerListId)")] VolunteerList $volunteerList,
        Csrf $csrf)
    {
        $this->assertListBelongsToStructure($volunteerList, $structure);

        $this->volunteerListManager->remove($volunteerList);

        return $this->redirectToRoute('management_structures_volunteer_lists_index', [
            'structureId' => $structure->getId(),
        ]);
    }

    /**
     * The STRUCTURE voter only covers {structureId}: the list taken from the
     * URL must belong to that very structure, or it is someone else's list.
     */
    private function assertListBelongsToStructure(?VolunteerList $volunteerList, Structure $structure) : VolunteerList
    {
        if (!$volunteerList
            || !$volunteerList->getStructure()
            || $volunteerList->getStructure()->getId() !== $structure->getId()) {
            throw $this->createNotFoundException();
        }

        return $volunteerList;
    }

    private function createSearchForm(Request $request, VolunteerList $volunteerList) : FormInterface
    {
        $currentUser = $this->security->getUser();

        // Create an array of choices for the structure filter, it contains all structures
        // from all volunteers ordered by the number of volunteers in each structure, descending.
        $structures = [];
        $counts     = [];
        foreach ($volunteerList->getVolunteers() as $volunteer) {
            foreach ($volunteer->getStructures() as $structure) {
                $structures[$structure->getId()] = $structure;
                if (!isset($counts[$structure->getId()])) {
                    $counts[$structure->getId()] = 0;
                }
                $counts[$structure->getId()]++;
            }
        }
        arsort($counts);
        $choices = [];
        foreach ($counts as $structureId => $count) {
            $choices[sprintf('%s (%d)', $structures[$structureId]->getName(), $count)] = $structureId;
        }

        return $this
            ->createFormBuilder([
                'only_enabled'      => true,
                'include_hierarchy' => true,
            ], [
                'csrf_protection' => false,
            ])
            ->setMethod('GET')
            ->add('criteria', TextType::class, [
                'label'    => 'manage_volunteers.search.label',
                'required' => false,
            ])
            ->add('only_enabled', CheckboxType::class, [
                'label'    => 'manage_volunteers.search.only_enabled',
                'required' => false,
            ])
            ->add('only_locked', CheckboxType::class, [
                'label'    => 'manage_volunteers.search.only_locked',
                'required' => false,
            ])
            ->add('only_users', CheckboxType::class, [
                'label'    => 'manage_volunteers.search.only_users',
                'required' => false,
            ])
            ->add('structures', ChoiceType::class, [
                'label'    => false,
                'choices'  => $choices,
                'multiple' => true,
                'expanded' => true,
            ])
            ->add('submit', SubmitType::class, [
                'label' => 'manage_volunteers.search.button',
            ])
            ->getForm()
            ->handleRequest($request);
    }

    private function createAddVolunteerForm(Request $request) : FormInterface
    {
        return $this
            ->createNamedFormBuilder('add_volunteer')
            ->add('externalId', VolunteerWidgetType::class, [
                'label' => false,
            ])
            ->add('submit', SubmitType::class, [
                'label' => 'base.button.save',
            ])
            ->getForm()
            ->handleRequest($request);
    }
}