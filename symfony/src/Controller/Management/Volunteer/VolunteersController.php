<?php

namespace App\Controller\Management\Volunteer;

use App\Base\BaseController;
use App\Communication\Processor\SimpleProcessor;
use App\Entity\Answer;
use App\Entity\Structure;
use App\Entity\Volunteer;
use App\Form\Model\Campaign;
use App\Form\Model\EmailTrigger;
use App\Form\Model\SmsTrigger;
use App\Form\Type\AudienceType;
use App\Form\Type\VolunteerType;
use App\Manager\AnswerManager;
use App\Manager\CampaignManager;
use App\Manager\CommunicationManager;
use App\Manager\DeletedVolunteerManager;
use App\Manager\MessageManager;
use App\Manager\PhoneManager;
use App\Manager\RedCallUserResolver;
use App\Manager\StructureManager;
use App\Manager\UserManager;
use App\Manager\VolunteerManager;
use App\Model\Csrf;
use App\Repository\VolunteerSyncSnapshotRepository;
use Bundles\PaginationBundle\Manager\PaginationManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Ramsey\Uuid\Uuid;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Bridge\Twig\Attribute\Template;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

#[Route(path: "management/volunteers", name: "management_volunteers_")]
class VolunteersController extends BaseController
{

    /**
     * @var VolunteerManager
     */
    private $volunteerManager;

    /**
     * @var StructureManager
     */
    private $structureManager;

    /**
     * @var CampaignManager
     */
    private $campaignManager;

    /**
     * @var CommunicationManager
     */
    private $communicationManager;

    /**
     * @var PhoneManager
     */
    private $phoneManager;

    /**
     * @var AnswerManager
     */
    private $answerManager;

    /**
     * @var PaginationManager
     */
    private $paginationManager;

    /**
     * @var MessageManager
     */
    private $messageManager;

    /**
     * @var TranslatorInterface
     */
    private $translator;

    /**
     * @var Environment
     */
    private $templating;

    /**
     * @var DeletedVolunteerManager
     */
    private $deletedVolunteerManager;

    /**
     * @var SimpleProcessor
     */
    private $simpleProcessor;

    private VolunteerSyncSnapshotRepository $snapshotRepository;

    /**
     * @var UserManager
     */
    private $userManager;

    /**
     * @var RedCallUserResolver
     */
    private $redCallUserResolver;

    public function __construct(VolunteerManager $volunteerManager,
        StructureManager $structureManager,
        CampaignManager $campaignManager,
        CommunicationManager $communicationManager,
        PhoneManager $phoneManager,
        AnswerManager $answerManager,
        PaginationManager $paginationManager,
        MessageManager $messageManager,
        TranslatorInterface $translator,
        Environment $templating,
        SimpleProcessor $simpleProcessor,
        DeletedVolunteerManager $deletedVolunteerManager,
        VolunteerSyncSnapshotRepository $snapshotRepository,
        UserManager $userManager,
        RedCallUserResolver $redCallUserResolver)
    {
        $this->userManager             = $userManager;
        $this->redCallUserResolver     = $redCallUserResolver;
        $this->volunteerManager        = $volunteerManager;
        $this->structureManager        = $structureManager;
        $this->campaignManager         = $campaignManager;
        $this->communicationManager    = $communicationManager;
        $this->phoneManager            = $phoneManager;
        $this->answerManager           = $answerManager;
        $this->paginationManager       = $paginationManager;
        $this->messageManager          = $messageManager;
        $this->translator              = $translator;
        $this->templating              = $templating;
        $this->simpleProcessor         = $simpleProcessor;
        $this->deletedVolunteerManager = $deletedVolunteerManager;
        $this->snapshotRepository      = $snapshotRepository;
    }

    /**
     * The RedCall operator (trusted user) sharing this volunteer's NIVOL, if
     * any. Replaces the old Volunteer::getUser() entity link.
     */
    private function getRedCallUser(Volunteer $volunteer) : ?\App\Entity\User
    {
        return $this->redCallUserResolver->resolve($volunteer);
    }

    #[Route(name: "list", path: "/{id}", requirements: ["id" => "\d+"], defaults: ["id" => null])]
    public function listAction(Request $request, ?Structure $structure = null)
    {
        if ($structure && !$this->isGranted('STRUCTURE', $structure)) {
            throw $this->createAccessDeniedException();
        }

        $search = $this->createSearchForm($request, $structure);

        $criteria               = null;
        $hideDisabled           = true;
        $filterUsers            = false;
        $filterLocked           = false;
        $filterIncludeHierarchy = true;
        if ($search->isSubmitted() && $search->isValid()) {
            $criteria     = $search->get('criteria')->getData();
            $hideDisabled = $search->get('only_enabled')->getData();
            $filterUsers  = $search->get('only_users')->getData();
            $filterLocked = $search->get('only_locked')->getData();
            if ($structure) {
                $filterIncludeHierarchy = $search->get('include_hierarchy')->getData();
            }
        }

        if ($structure) {
            $queryBuilder = $this->volunteerManager->searchInStructureQueryBuilder($structure, $criteria, $hideDisabled, $filterUsers, $filterIncludeHierarchy, $filterLocked);
        } else {
            $queryBuilder = $this->volunteerManager->searchQueryBuilder($criteria, $hideDisabled, $filterUsers, $filterLocked);
        }

        $pager = $this->paginationManager->getPager($queryBuilder);

        // Warm the shared resolver cache for the whole page in one query so the
        // per-card redcall_user()/redcall_user_enabled() calls don't N+1.
        $this->redCallUserResolver->preload($pager->getCurrentPageResults());

        return $this->render('management/volunteers/list.html.twig', [
            'search'     => $search->createView(),
            'volunteers' => $pager,
            'structure'  => $structure,
        ]);
    }

    #[Route(path: "/manual-update/{id}", name: "manual_update")]
    #[IsGranted("VOLUNTEER", subject: "volunteer")]
    public function manualUpdateAction(Request $request, Volunteer $volunteer)
    {
        $isCreate = !$volunteer->getId();

        if (!$isCreate && $this->deletedVolunteerManager->isDeleted($volunteer->getExternalId())) {
            $this->addFlash('alert', $this->translator->trans('manage_volunteers.form.deleted_volunteer_warning'));
        }

        $oldVolunteer = clone $volunteer;
        $oldPhone     = $volunteer->getPhone() ? clone $volunteer->getPhone() : null;

        $form = $this
            ->createForm(VolunteerType::class, $volunteer)
            ->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            // Locks volunteer from being touched by the next CSV sync
            if ($volunteer->shouldBeLocked($oldVolunteer)) {
                $volunteer->setLocked(true);
            }

            // Manually-created volunteers are never in the CSV — pin lastSyncedAt
            // to the year 2100 so the Finalize sweep does not anonymize them.
            if (!$volunteer->getId()) {
                $volunteer->setLastSyncedAt(new \DateTime('2100-12-31'));
            }

            // Automatically lock phone & email if necessary
            if ($oldPhone && $volunteer->getPhone() && $oldPhone->getId() !== $volunteer->getPhone()->getId()
                || !$oldPhone && $volunteer->getPhone() || $oldPhone && !$volunteer->getPhone()) {
                $volunteer->setPhoneNumberLocked(true);
            }
            if ($oldVolunteer->getEmail() !== $volunteer->getEmail()) {
                $volunteer->setEmailLocked(true);
            }

            try {
                $this->volunteerManager->save($volunteer);
                foreach ($volunteer->getPhones() as $phone) {
                    $this->phoneManager->save($phone);
                }
            } catch (UniqueConstraintViolationException $e) {
                // See SpaceController::phone
                $this->addFlash('alert', $this->translator->trans('base.error'));

                return $this->redirectToRoute('management_volunteers_manual_update', array_merge([
                    'id' => $volunteer->getId(),
                ], $request->query->all()));
            }

            if ($isCreate) {
                $this->addFlash('success', $this->translator->trans('manage_volunteers.form.added'));
            } else {
                $this->addFlash('success', $this->translator->trans('manage_volunteers.form.updated'));
            }

            if ($isCreate && $this->isGranted('ROLE_ADMIN')) {
                return $this->redirectToRoute('management_volunteers_edit_structures', [
                    'id' => $volunteer->getId(),
                ]);
            }

            return $this->redirectToRoute('management_volunteers_manual_update', array_merge($request->query->all(), [
                'id' => $volunteer->getId(),
            ]));
        }

        if (!$isCreate) {
            $delete = $this->createDeletionForm($request, $volunteer);
            if ($delete->isSubmitted() && $delete->isValid()) {
                return $this->redirectToRoute('management_volunteers_delete', [
                    'volunteerId' => $volunteer->getId(),
                    'answerId'    => $delete->has('answer') ? $delete->get('answer')->getData()->getId() : null,
                ]);
            }
        }

        return $this->render('management/volunteers/form.html.twig', [
            'form'      => $form->createView(),
            'isCreate'  => $isCreate,
            'volunteer' => $volunteer,
            'delete'    => !$isCreate ? $delete->createView() : null,
            'answerId'  => ($request->attributes->get('answerId') ?? $request->query->get('answerId') ?? $request->request->get('answerId')),
            'messages'  => $this->messageManager->getLatestMessagesForVolunteer($volunteer),
        ]);
    }

    #[Route(path: "/create", name: "create")]
    public function createAction(Request $request)
    {
        $volunteer = new Volunteer();
        $volunteer->setExternalId(Uuid::uuid4());

        return $this->manualUpdateAction($request, $volunteer);
    }

    #[Route(path: "/sync-log/{id}", name: "sync_log")]
    #[IsGranted("ROLE_ADMIN")]
    public function syncLog(Volunteer $volunteer)
    {
        $snapshot = $this->snapshotRepository->findOneByExternalId($volunteer->getExternalId());

        return $this->render('management/volunteers/sync_log.html.twig', [
            'volunteer' => $volunteer,
            'snapshot'  => $snapshot,
            'payload'   => $snapshot?->getPayloadArray(),
            'raw'       => $snapshot?->getPayload(),
        ]);
    }

    #[Route(path: "/edit-structures/{id}", name: "edit_structures")]
    #[IsGranted("ROLE_ADMIN")]
    public function editStructures(Volunteer $volunteer)
    {
        return $this->render('management/volunteers/structures.html.twig', [
            'volunteer' => $volunteer,
        ]);
    }

    #[Route(path: "/remove-all-structures/{csrf}/{id}", name: "remove_all_structures")]
    #[IsGranted("ROLE_ADMIN")]
    public function removeAllStructures(string $csrf, Volunteer $volunteer)
    {
        $this->validateCsrfOrThrowNotFoundException('volunteer', $csrf);

        foreach ($volunteer->getStructures() as $structure) {
            $volunteer->removeStructure($structure);
        }

        $this->volunteerManager->save($volunteer);

        return $this->redirectToRoute('management_volunteers_edit_structures', [
            'id' => $volunteer->getId(),
        ]);
    }

    #[Route(path: "/add-structure/{csrf}/{id}", name: "add_structure")]
    #[IsGranted("ROLE_ADMIN")]
    public function addStructure(Request $request, string $csrf, Volunteer $volunteer)
    {
        $this->validateCsrfOrThrowNotFoundException('volunteer', $csrf);

        $structureId = ($request->attributes->get('structure') ?? $request->query->get('structure') ?? $request->request->get('structure'));
        if (!$structureId) {
            throw $this->createNotFoundException();
        }

        $parentStructure = $this->structureManager->find($structureId);
        if (!$parentStructure) {
            throw $this->createNotFoundException();
        }

        $this->structureManager->addStructureAndItsChildrenToVolunteer($volunteer, $parentStructure);

        $this->volunteerManager->save($volunteer);

        return $this->redirectToRoute('management_volunteers_edit_structures', [
            'id' => $volunteer->getId(),
        ]);
    }

    #[Route(path: "/delete-structure/{csrf}/{volunteerId}/{structureId}", name: "delete_structure")]
    #[IsGranted("ROLE_ADMIN")]
    public function deleteStructure(string $csrf,
        #[MapEntity(expr: "repository.find(volunteerId)")] Volunteer $volunteer,
        #[MapEntity(expr: "repository.find(structureId)")] Structure $structure)
    {
        $this->validateCsrfOrThrowNotFoundException('volunteer', $csrf);

        $volunteer->removeStructure($structure);

        $this->volunteerManager->save($volunteer);

        return $this->redirectToRoute('management_volunteers_edit_structures', [
            'id' => $volunteer->getId(),
        ]);
    }

    #[Route(path: "/delete/{volunteerId}/{answerId}", name: "delete", defaults: ["answerId" => null])]
    #[Template("management/volunteers/delete.html.twig")]
    #[IsGranted("VOLUNTEER", subject: "volunteer")]
    public function deleteAction(Request $request,
        SimpleProcessor $processor,
        #[MapEntity(expr: "repository.find(volunteerId)")] Volunteer $volunteer,
        #[MapEntity(expr: "answerId ? repository.find(answerId) : null")] ?Answer $answer = null)
    {
        if ($this->redCallUserResolver->isProtected($volunteer)) {
            throw $this->createNotFoundException();
        }

        // The answer is displayed and mailed to managers: it must be one of
        // this volunteer's own replies.
        if ($answer && (!$answer->getMessage() || $answer->getMessage()->getVolunteer()->getId() !== $volunteer->getId())) {
            throw $this->createNotFoundException();
        }

        $form = $this->createFormBuilder()
                     ->add('cancel', SubmitType::class, [
                         'label' => 'manage_volunteers.anonymize.cancel',
                         'attr'  => [
                             'class' => 'btn btn-success',
                         ],
                     ])
                     ->add('confirm', SubmitType::class, [
                         'label' => 'manage_volunteers.anonymize.confirm',
                         'attr'  => [
                             'class' => 'btn btn-danger',
                         ],
                     ])
                     ->getForm()
                     ->handleRequest($request);

        // "Cancel" is a submit button too (hidden by JS only): act on "confirm" alone.
        if ($form->isSubmitted() && $form->isValid() && $form->get('confirm')->isClicked()) {
            $trigger = $this->deleteVolunteer($volunteer, $answer, $processor);

            if ($trigger) {
                return $this->redirectToRoute('communication_index', [
                    'id' => $trigger->getId(),
                ]);
            }

            $this->addFlash('danger', 'manage_volunteers.anonymize.not_linked');
        }

        return [
            'volunteer' => $volunteer,
            'answer'    => $answer,
            'form'      => $form->createView(),
        ];
    }

    #[Route(name: "list_user_structures", path: "/list-user-structures")]
    public function listUserStructures(Request $request)
    {
        $volunteer = $this->getVolunteerById(($request->attributes->get('id') ?? $request->query->get('id') ?? $request->request->get('id')));

        $user = $this->getRedCallUser($volunteer);
        if (!$user || !$user->isVerified()) {
            throw $this->createNotFoundException();
        }

        return $this->json([
            'title' => $this->translator->trans('manage_volunteers.can_trigger', [
                // The client inserts the title with .html(): escape user data.
                '%name%' => htmlspecialchars($volunteer->getDisplayName(), ENT_QUOTES),
            ]),
            'body'  => $this->renderView('management/volunteers/user_structures.html.twig', [
                'user' => $user,
            ]),
        ]);
    }

    #[Route(path: "/toggle-lock-{id}/{token}", name: "toggle_lock")]
    #[IsGranted("VOLUNTEER", subject: "volunteer")]
    #[Template("management/volunteers/volunteer.html.twig")]
    public function toggleLock(Volunteer $volunteer, Csrf $token)
    {
        $volunteer->setLocked(1 - $volunteer->isLocked());

        $this->volunteerManager->save($volunteer);

        return $this->getContext($volunteer);
    }

    #[Route(path: "/toggle-enable-{id}/{token}", name: "toggle_enable")]
    #[IsGranted("VOLUNTEER", subject: "volunteer")]
    #[Template("management/volunteers/volunteer.html.twig")]
    public function toggleEnable(Volunteer $volunteer, Csrf $token)
    {
        if ($this->redCallUserResolver->isProtected($volunteer) && $volunteer->isEnabled()) {
            throw $this->createNotFoundException();
        }

        $volunteer->setEnabled(1 - $volunteer->isEnabled());

        $this->volunteerManager->save($volunteer);

        return $this->getContext($volunteer);
    }

    private function getContext(Volunteer $volunteer)
    {
        return [
            'volunteer' => $volunteer,
        ];
    }

    private function deleteVolunteer(Volunteer $volunteer,
        ?Answer $answer,
        SimpleProcessor $processor) : ?\App\Entity\Campaign
    {
        // Sending a message to the volunteer to let him know he is now removed
        $sms = new SmsTrigger();
        $sms->setLanguage('fr');

        $campaign = new Campaign($sms);

        $campaign->label = $this->translator->trans('manage_volunteers.anonymize.campaign.subject', [
            '%external-id%' => $volunteer->getExternalId(),
        ]);

        $sms->setAudience(AudienceType::createEmptyData([
            'volunteers' => [$volunteer->getId()],
        ]));

        $sms->setMessage(
            $this->translator->trans('manage_volunteers.anonymize.campaign.sms_content')
        );

        $trigger = $this->campaignManager->launchNewCampaign($campaign, $processor);

        if (!$trigger) {
            return null;
        }

        // Sending a message inviting redcall users managing volunteer's structure to complete data deletion
        $email = new EmailTrigger();
        $email->setLanguage('fr');

        $audience = [];
        foreach ($volunteer->getStructures() as $structure) {
            /** @var Structure $structure */
            foreach ($structure->getVolunteers() as $structureVolunteer) {
                /** @var Volunteer $volunteer */
                if ($this->getRedCallUser($structureVolunteer)) {
                    $audience[] = $structureVolunteer->getId();
                }
            }
        }

        $email->setAudience(AudienceType::createEmptyData([
            'volunteers' => array_unique($audience),
        ]));

        $email->setSubject($this->translator->trans('manage_volunteers.anonymize.campaign.email.title', [
            '%external-id%' => $volunteer->getExternalId(),
        ]));

        $email->setMessage($this->templating->render('management/volunteers/delete_email.html.twig', [
            'volunteer'   => $volunteer,
            'answer'      => $answer,
            'website_url' => getenv('WEBSITE_URL'),
        ]));

        $communication = $this->communicationManager->createCommunicationEntityFromTrigger($email);
        if (!$communication->getMessageCount()) {
            return $trigger;
        }

        $communication = $this->communicationManager->createNewCommunication($trigger, $email, $communication);
        if ($communication->getMessageCount()) {
            $this->communicationManager->launchNewCommunication($trigger, $communication);
        }

        $actor = $this->getUser();
        $this->volunteerManager->anonymize(
            $volunteer,
            $actor instanceof \App\Entity\User ? $actor : null,
            'admin: manual'
        );

        return $trigger;
    }

    private function createSearchForm(Request $request, ?Structure $structure) : FormInterface
    {
        $builder = $this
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
            ]);

        if ($structure) {
            $builder->add('include_hierarchy', CheckboxType::class, [
                'label'    => 'manage_volunteers.search.include_hierarchy',
                'required' => false,
            ]);
        }

        return $builder
            ->add('submit', SubmitType::class, [
                'label' => 'manage_volunteers.search.button',
            ])
            ->getForm()
            ->handleRequest($request);
    }

    private function createDeletionForm(Request $request, Volunteer $volunteer) : FormInterface
    {
        $builder      = $this->createFormBuilder();
        $queryBuilder = $this->answerManager->getVolunteerAnswersQueryBuilder($volunteer);
        $choices      = $queryBuilder->getQuery()->getResult();

        if (count($choices) > 0) {
            $builder->add('answer', EntityType::class, [
                'class'         => Answer::class,
                'query_builder' => $this->answerManager->getVolunteerAnswersQueryBuilder($volunteer),
                'choice_label'  => function (Answer $answer) {
                    return sprintf('%s: %s', $answer->getReceivedAt()->format('d/m/Y H:i'), $answer->getRaw());
                },
                'multiple'      => false,
                'expanded'      => false,
                'required'      => true,
                'label'         => 'manage_volunteers.anonymize.choose_answer',
                'constraints'   => new NotBlank(),
            ]);
        }

        return $builder
            ->add('delete', SubmitType::class, [
                'label' => 'base.button.delete',
                'attr'  => [
                    'class' => 'btn-danger',
                ],
            ])
            ->getForm()
            ->handleRequest($request);
    }

    private function getVolunteerById(?int $id) : Volunteer
    {
        $volunteer = $this->volunteerManager->find($id);

        if (null === $id) {
            throw $this->createNotFoundException();
        }

        if (!$this->isGranted('VOLUNTEER', $volunteer)) {
            throw $this->createAccessDeniedException();
        }

        return $volunteer;
    }
}
