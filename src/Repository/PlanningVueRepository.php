<?php

namespace App\Repository;

use App\Entity\Planningvue;
use App\Entity\Session;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\DBAL\Exception;
use Monolog\Logger;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Cache\CacheInterface;


class PlanningVueRepository extends ServiceEntityRepository
{

    public function __construct(
        ManagerRegistry               $registry,
        private CacheInterface        $cache,
        private Security              $security,
        private UrlGeneratorInterface $router,
        private LoggerInterface       $logger
    )
    {
        parent::__construct($registry, PlanningVue::class);
    }

    /**
     * @throws Exception
     */
    public function getConfigUser(int $idSession, int $idPlanning): array
    {
        $currentUser = $this->security->getUser();
        $currentUserId = $currentUser?->getUserIdentifier();


        $conn = $this->getEntityManager()->getConnection();
        $sql = 'EXEC ps_PlanningVueSelect @IdPlanning = :IdPlanning, @IdSession = :IdSession';
        $params = [
            'IdPlanning' => $idPlanning,
            'IdSession' => $idSession,
        ];

        $result = $conn->executeQuery($sql, $params)->fetchAllAssociative();

        $structuredData = [];

        $baseImageUrl = $this->router->generate('api_serve_image_file', ['id' => 999999], UrlGeneratorInterface::ABSOLUTE_PATH);
        $baseImageUrl = str_replace('999999', '', $baseImageUrl);

        foreach ($result as $row) {
            $idVue = (int)$row['IdPlanningVue'];
            $isLocked = false;
            $cacheKey = 'edit_config_' . $idVue;

            $cacheItem = $this->cache->getItem($cacheKey);

            if ($cacheItem->isHit()) {
                $ownerId = $cacheItem->get();

                if ($ownerId !== $currentUserId) {
                    $isLocked = true;
                }
            }

            $image = null;
            if (!empty($row['IdPlanningImage'])) {
                $image = [
                    'image' => $baseImageUrl . $row['IdPlanningImage'],
                    'id' => $row['IdPlanningImage']
                ];
            }

            $structuredData[] = [
                'IdPlanningVue' => $idVue,
                'DescriptionPlanningVue' => $row['DescriptionPlanningVue'],
                'LibellePlanningVue' => $row['LibellePlanningVue'],
                'Group' => [
                    'ChampsPremierGroupePlanningVue' => $row['ChampsPremierGroupePlanningVue'],
                    'ChampsDeuxiemeGroupePlanningVue' => $row['ChampsDeuxiemeGroupePlanningVue']
                ],
                'PlanningVueImage' => $image,
                'isLocked' => $isLocked,
            ];
        }


        return ['Configs' => $structuredData];
    }


    /**
     * @throws Exception
     */
    public function getNonWorkingDates(string|null $years, int|null $idPlanningVue, string|null $typeJourCode = null): array
    {

        $conn = $this->getEntityManager()->getConnection();

        $sql = 'EXEC ps_PlanningJourNonTravailleSelect @Years = :Years, @IdPlanningVue = :IdPlanningVue, @TypeJourCode = :TypeJourCode';
        $params = [
            'Years' => $years,
            'IdPlanningVue' => $idPlanningVue,
            'TypeJourCode' => $typeJourCode,
        ];
        $result = $conn->executeQuery($sql, $params)->fetchAllAssociative();

        return $result;

    }

    /**
     * @throws Exception
     */
    public function createNonWorkingDates(array $data, LoggerInterface $logger)
    {

        $date = new \DateTime()->setTimestamp((int)($data['nonWorkingDate'] / 1000));

        $conn = $this->getEntityManager()->getConnection();
        $sql = 'EXEC ps_PlanningJourNontravailleUpdateInsert @DatePlanningJourNontravaille = :DatePlanningJourNontravaille, @TypeJourCode = :TypeJourCode';
        $dbResult = $conn->executeQuery($sql, [
            'DatePlanningJourNontravaille' => $date->format('Y-m-d\TH:i:s'),
            'TypeJourCode' => $data['typeJourCode'],
        ])->fetchAllAssociative();

        if (empty($dbResult)) {
            throw new \RuntimeException("La procédure d'insertion du jour non travaillé n'a rien retourné.", 500);
        }

        $result = $dbResult[0];

        if ((int)$result['LignesInserees'] === 0) {
            throw new BadRequestHttpException("Aucun jour non travaillé n'a été ajouté. Veuillez vérifier les données fournies.");
        }

        $logger->debug(json_encode($result));

        return $result['NouvelId'];
    }

    /**
     * @throws Exception
     */
    public function deleteNonWorkingDates(int $idDate): array
    {
        $conn = $this->getEntityManager()->getConnection();
        $sql = 'EXEC ps_PlanningJourNonTravailleDelete @IdDate = :IdDate';
        $dbResult = $conn->executeQuery($sql, ['IdDate' => $idDate])->fetchAllAssociative();

        if (empty($dbResult)) {
            throw new \RuntimeException("La procédure de suppression du jour non travaillé n'a rien retourné.", 500);
        }

        $result = $dbResult[0];

        if (!isset($result['LignesSupprimee']) || (int)$result['LignesSupprimee'] === 0) {
            throw new NotFoundHttpException("Aucun jour non travaillé n'a été supprimé (ID introuvable).");
        }


        return ['LignesSupprimee' => $result, 'date' => $result['DatePlanningJourNontravaille']];
    }


    /**
     * @throws Exception
     */
    public function getLastVue(Session $user, int $idPlanning): array
    {
        $conn = $this->getEntityManager()->getConnection();
        $idPersonnel = $user->getIdpersonnel();

        // 1. Tente de récupérer la dernière vue de l'utilisateur
        $sqlPref = 'EXEC ps_ParametreSelect @IdParametre = \'Planning.DerniereVue\', @IdPersonnel = :IdPersonnel, @Mode = 2';
        $prefResult = $conn->executeQuery($sqlPref, ['IdPersonnel' => $idPersonnel])->fetchAssociative();

        // 2. Si une préférence est trouvée, on vérifie qu'elle existe toujours
        if ($prefResult && isset($prefResult['ValeurParametre'])) {
            $sqlCheck = 'SELECT IdPlanningVue FROM PlanningVue WHERE IdPlanningVue = :idPlanningVue';
            $existingVue = $conn->executeQuery($sqlCheck, ['idPlanningVue' => $prefResult['ValeurParametre']])->fetchAssociative();

            // Si elle existe, on retourne directement le résultat (Fin de la fonction)
            if ($existingVue) {
                return $existingVue;
            }
        }

        // 3. FALLBACK : Si on arrive ici, c'est qu'il n'y a pas de préférence OU qu'elle a été supprimée.
        // On exécute la requête de secours (écrite une seule fois).
        $sqlFallback = 'EXEC ps_PlanningVueSelect @IdPlanning = :idPlanning, @IdSession = :idPersonnel';

        $vuesDisponibles = $conn->executeQuery($sqlFallback, [
            'idPlanning' => $idPlanning,
            'idPersonnel' => $idPersonnel,
        ])->fetchAllAssociative();

        // Si vraiment aucune vue n'est dispo, on lève l'exception
        if (!$vuesDisponibles) {
            throw new NotFoundHttpException("Aucune vue disponible pour l'utilisateur");
        }

        return $vuesDisponibles;

    }

    /**
     * @throws Exception
     */
    public function setLastVue(Session $user, int $idVue): void
    {
        $sql = 'EXEC ps_ParametreSessionInsertUpdate @IdParametre = \'Planning.DerniereVue\', @IdPersonnel = :IdPersonnel, @ValeurParametreSession = :ValeurParametreSession';
        $conn = $this->getEntityManager()->getConnection();

        $conn->executeQuery($sql, [
            'IdPersonnel' => $user->getIdpersonnel(),
            'ValeurParametreSession' => $idVue,
        ]);
    }

    /**
     * @throws Exception
     */
    public function getVue(int $id, LoggerInterface $logger): array
    {
        $sql = 'EXEC ps_PlanningVueFiltreListeSelect @IdPlanningVue = :IdPlanningVue';
        $conn = $this->getEntityManager()->getConnection();

        $result = $conn->executeQuery($sql, ['IdPlanningVue' => $id])->fetchAllAssociative();

        $logger->debug('Résultat de la requête pour l\'ID ' . $id . ': ' . json_encode($result));

        if (!$result) {
            throw new NotFoundHttpException('Auncun type de filtre trouvé pour cette vue: ' . $id);
        }
        $structuredData = [];

        foreach ($result as $row) {
            $sql = 'EXEC ps_PlanningVueFiltreValeurSelect @IdPlanningVue = :IdPlanningVue, @IdFiltre = :IdFiltre, @EstFiltreGandara = :EstFiltreGandara';
            $logger->debug('Row ' . ' : ' . json_encode($row));
            $params = [
                'IdPlanningVue' => $id,
                'IdFiltre' => $row['IdTypeFiltre'],
                'EstFiltreGandara' => $row['EstFiltreGandara'],
            ];

            $values = $conn->executeQuery($sql, $params)->fetchAllAssociative();

            $logger->debug('Valeurs pour le filtre ' . $row['NomFiltre'] . ': ' . json_encode($values));
            $logger->debug('Row ' . ' : ' . json_encode($row));
            $structuredData[] = [
                'IdFiltre' => $row['IdTypeFiltre'],
                'LibelleFiltre' => $row['NomFiltre'],
                'EstFiltreGandara' => $row['EstFiltreGandara'] === 1,
                'Valeurs' => $values,
            ];

        }

        if ($id === 0) {
            return ['filtrePerso' => $structuredData, 'planningVue' => [
                'IdPlanningVue' => 0,
                'DescriptionPlanningVue' => '',
                'LibellePlanningVue' => '',
                'Group' => [
                    'ChampsPremierGroupePlanningVue' => '',
                    'ChampsDeuxiemeGroupePlanningVue' => ''
                ],
                'chantierEvenement' => false,
                'paieEvenement' => false,
                'persoEvenement' => false,
                'IdPlanningImage' => null,
                'isLocked' => false,
            ]];
        }
        $sql = 'SELECT * FROM PlanningVue WHERE IdPlanningVue = :IdPlanningVue';
        $params = [
            'IdPlanningVue' => $id,
        ];
        $result = $conn->executeQuery($sql, $params)->fetchAssociative();

        $baseImageUrl = $this->router->generate('api_serve_image_file', ['id' => 999999], UrlGeneratorInterface::ABSOLUTE_PATH);
        $baseImageUrl = str_replace('999999', '', $baseImageUrl);

        $image = null;
        if (!empty($result['IdPlanningImage'])) {
            $image = [
                'image' => $baseImageUrl . $result['IdPlanningImage'],
                'id' => $result['IdPlanningImage']
            ];
        }

        $structurePlanningVue = [
            'IdPlanningVue' => $id,
            'DescriptionPlanningVue' => $result['DescriptionPlanningVue'],
            'LibellePlanningVue' => $result['LibellePlanningVue'],
            'Group' => [
                'ChampsPremierGroupePlanningVue' => $result['ChampsPremierGroupePlanningVue'],
                'ChampsDeuxiemeGroupePlanningVue' => $result['ChampsDeuxiemeGroupePlanningVue']
            ],
            'chantierEvenement' => $result['FiltreChantierPlanningVue'] === 1,
            'paieEvenement' => $result['FiltreSocialPlanningVue'] === 1,
            'persoEvenement' => $result ['FiltreAutresPlanningVue'] === 1,
            'PlanningVueImage' => $image,
            'isLocked' => false,
        ];

        $sql = 'SELECT S.Id, S.Nom
                    FROM PlanningVueAttribution
                    LEFT JOIN v_Personnel S ON S.Id = PlanningVueAttribution.IdSession
                    WHERE IdPlanningVue = :IdPlanningVue
                    ';
        $params = [
            'IdPlanningVue' => $id,
        ];
        $utilisateursAutorises = $conn->executeQuery($sql, $params)->fetchAllAssociative();

        return ['filtrePerso' => $structuredData, 'planningVue' => $structurePlanningVue, 'utilisateursAutorises' => $utilisateursAutorises];

    }

    /**
     * =     *@throws \Throwable
     */
    public function setVue(int $id, array $planningVue, array $filtrePerso, array $utilisateursAutorises, LoggerInterface $logger): array
    {
        $conn = $this->getEntityManager()->getConnection();

        $jsonUsers = json_encode($utilisateursAutorises);
        $logger->debug('Mise à jour de la vue avec les données: ' . json_encode($planningVue) . ', filtres: ' . json_encode($filtrePerso) . ', utilisateurs: ' . $jsonUsers);

        return $conn->transactional(function ($conn) use ($id, $planningVue, $filtrePerso, $jsonUsers, $logger) {
            // Mise à jour de la vue
            $sqlSetplanningVue = '
                    EXEC ps_PlanningVueUpdateInsert
                    @IdPlanningVue = :IdPlanningVue,
                    @DescriptionPlanningVue = :DescriptionPlanningVue,
                    @LibellePlanningVue = :LibellePlanningVue,
                    @ChampsPremierGroupePlanningVue = :ChampsPremierGroupePlanningVue,
                    @ChampsDeuxiemeGroupePlanningVue = :ChampsDeuxiemeGroupePlanningVue,
                    @FiltreChantierPlanningVue = :FiltreChantierPlanningVue,
                    @FiltreSocialPlanningVue = :FiltreSocialPlanningVue,
                    @FiltreAutresPlanningVue = :FiltreAutresPlanningVue,
                    @IdPlanningImage = :IdPlanningImage,
                    @JsonUtilisateurs = :JsonUtilisateurs';

            $conn->executeQuery($sqlSetplanningVue, [
                'IdPlanningVue' => $id,
                'DescriptionPlanningVue' => $planningVue['DescriptionPlanningVue'],
                'LibellePlanningVue' => $planningVue['LibellePlanningVue'],
                'ChampsPremierGroupePlanningVue' => $planningVue['Group']['ChampsPremierGroupePlanningVue'],
                'ChampsDeuxiemeGroupePlanningVue' => $planningVue['Group']['ChampsDeuxiemeGroupePlanningVue'] ?? NULL,
                'FiltreChantierPlanningVue' => $planningVue['chantierEvenement'] ? 1 : 0,
                'FiltreSocialPlanningVue' => $planningVue['paieEvenement'] ? 1 : 0,
                'FiltreAutresPlanningVue' => $planningVue['persoEvenement'] ? 1 : 0,
                'IdPlanningImage' => $planningVue['IdPlanningImage'] ?? null,
                'JsonUtilisateurs' => $jsonUsers,
            ]);


            // Mise à jour des filtres personnalisés
            foreach ($filtrePerso as $filtre) {
                $logger->debug('Mise à jour du filtre: ' . json_encode($filtre));

                $valeursFormatees = array_map(function ($val) {
                    return "'" . $val . "'";
                }, $filtre['Valeurs']);
                $valeurFiltre = implode(', ', $valeursFormatees);


                $sqlSetFilterPerso = 'EXEC ps_PlanningVueFiltreInsertUpdateDelete @IdPlanningVue = :IdPlanningVue, @IdFiltre = :IdFiltre, @EstFiltreGandara = :EstFiltreGandara, @ValeurFiltre = :ValeurFiltre';
                $conn->executeQuery($sqlSetFilterPerso, [
                    'IdPlanningVue' => $id,
                    'IdFiltre' => $filtre['IdFiltre'],
                    'EstFiltreGandara' => $filtre['EstFiltreGandara'],
                    'ValeurFiltre' => $valeurFiltre
                ]);
            }

            $sql = 'SELECT * FROM PlanningVue WHERE IdPlanningVue = :IdPlanningVue';
            $params = [
                'IdPlanningVue' => $id,
            ];
            $result = $conn->executeQuery($sql, $params)->fetchAssociative();
            if (!$result) {
                throw new NotFoundHttpException("Impossible de relire la vue après sa mise à jour.");
            }

            $baseImageUrl = $this->router->generate('api_serve_image_file', ['id' => 999999], UrlGeneratorInterface::ABSOLUTE_PATH);
            $baseImageUrl = str_replace('999999', '', $baseImageUrl);

            $image = null;
            if (!empty($result['IdPlanningImage'])) {
                $image = [
                    'image' => $baseImageUrl . $result['IdPlanningImage'],
                    'id' => $result['IdPlanningImage']
                ];
            }


            $structurePlanningVue = [
                'IdPlanningVue' => $id,
                'DescriptionPlanningVue' => $result['DescriptionPlanningVue'],
                'LibellePlanningVue' => $result['LibellePlanningVue'],
                'Group' => [
                    'ChampsPremierGroupePlanningVue' => $result['ChampsPremierGroupePlanningVue'],
                    'ChampsDeuxiemeGroupePlanningVue' => $result['ChampsDeuxiemeGroupePlanningVue']
                ],
                'PlanningVueImage' => $image,
                'isLocked' => false,
            ];

            return $structurePlanningVue;
        });

    }

    /**
     * @throws \Throwable
     */
    public function createVue(array $planningVue, array $filtrePerso, array $utilisateursAutorises, string $idPlanning, int $idUser, LoggerInterface $logger)
    {
        $conn = $this->getEntityManager()->getConnection();

        $logger->debug('Mise à jour de la vue avec les données: ' . json_encode($planningVue) . ', filtres: ' . json_encode($filtrePerso) . ', utilisateurs: ' . json_encode($utilisateursAutorises));

        return $conn->transactional(function ($conn) use ($planningVue, $filtrePerso, $utilisateursAutorises, $idPlanning, $idUser, $logger) {
            $sql = 'EXEC ps_PlanningVueUpdateInsert @IdPlanning = :IdPlanning, @IdSession = :IdSession, @DescriptionPlanningVue = :DescriptionPlanningVue, @LibellePlanningVue = :LibellePlanningVue, @ChampsPremierGroupePlanningVue = :ChampsPremierGroupePlanningVue, @ChampsDeuxiemeGroupePlanningVue = :ChampsDeuxiemeGroupePlanningVue, @FiltreChantierPlanningVue = :FiltreChantierPlanningVue, @FiltreSocialPlanningVue = :FiltreSocialPlanningVue, @FiltreAutresPlanningVue = :FiltreAutresPlanningVue, @IdPlanningImage = :IdPlanningImage, @JsonUtilisateurs = :JsonUtilisateurs';

            $jsonUsers = json_encode($utilisateursAutorises);

            $params = [
                'IdPlanning' => $idPlanning,
                'IdSession' => $idUser,
                'DescriptionPlanningVue' => $planningVue['DescriptionPlanningVue'],
                'LibellePlanningVue' => $planningVue['LibellePlanningVue'],
                'ChampsPremierGroupePlanningVue' => $planningVue['Group']['ChampsPremierGroupePlanningVue'],
                'ChampsDeuxiemeGroupePlanningVue' => $planningVue['Group']['ChampsDeuxiemeGroupePlanningVue'] ?? NULL,
                'FiltreChantierPlanningVue' => $planningVue['chantierEvenement'] ? 1 : 0,
                'FiltreSocialPlanningVue' => $planningVue['paieEvenement'] ? 1 : 0,
                'FiltreAutresPlanningVue' => $planningVue['persoEvenement'] ? 1 : 0,
                'IdPlanningImage' => $planningVue['IdPlanningImage'] ?? null,
                'JsonUtilisateurs' => $jsonUsers,
            ];

            $result = $conn->executeQuery($sql, $params)->fetchAssociative();
            $logger->debug('Résultat de la création de la vue: ' . json_encode($result));

            if ($result === false) {
                throw new \RuntimeException("La création de la vue a échoué (aucun retour de la procédure).");
            }

            $newId = $result['IdPlanningVue'];

            $result = [
                'IdPlanningVue' => (int)$newId,
                'DescriptionPlanningVue' => $result['DescriptionPlanningVue'],
                'LibellePlanningVue' => $result['LibellePlanningVue'],
                'Group' => [
                    'ChampsPremierGroupePlanningVue' => $result['ChampsPremierGroupePlanningVue'],
                    'ChampsDeuxiemeGroupePlanningVue' => $result['ChampsDeuxiemeGroupePlanningVue']
                ],
                'IdPlanningImage' => $result['IdPlanningImage'],
                'isLocked' => false,
            ];

            foreach ($filtrePerso as $filtre) {
                $valeursFormatees = array_map(function ($val) {
                    return "'" . $val . "'";
                }, $filtre['Valeurs']);
                $valeurFiltre = implode(', ', $valeursFormatees);

                $logger->debug('Mise à jour du filtre: ' . json_encode($filtre));
                $sqlSetFilterPerso = 'EXEC ps_PlanningVueFiltreInsertUpdateDelete @IdPlanningVue = :IdPlanningVue, @IdFiltre = :IdFiltre, @EstFiltreGandara = :EstFiltreGandara, @ValeurFiltre = :ValeurFiltre';
                $conn->executeQuery($sqlSetFilterPerso, [
                    'IdPlanningVue' => $newId,
                    'IdFiltre' => $filtre['IdFiltre'],
                    'EstFiltreGandara' => $filtre['EstFiltreGandara'],
                    'ValeurFiltre' => $valeurFiltre
                ]);
            }
            return $result;

        });


    }

    /**
     * @throws Exception
     */
    public function deleteVue(int $id, LoggerInterface $logger): array
    {
        $conn = $this->getEntityManager()->getConnection();
        $sql = 'EXEC ps_PlanningVueDelete @IdPlanningVue = :IdPlanningVue';
        $params = [
            'IdPlanningVue' => $id,
        ];

        $result = $conn->fetchAssociative($sql, $params);

        if (!$result) throw new \RuntimeException("Erreur lors de la suppression de la vue (ID : $id). Aucune réponse de la procédure stockée.", 500);

        $nbLignes = $result['LignesAffectees'];

        if ($nbLignes === 0) {
            $logger->warning("Aucune vue n'a été supprimée (ID introuvable : $id)");
            return [];
        } else {
            $logger->info("$nbLignes vue(s) supprimée(s) avec succès.");

            return ['message' => 'Vue supprimée avec succès.'];
        }

    }

    /**
     * @throws Exception
     */
    public function getAffichage(int $idPersonnel, string $typeSupport, ?string $typeEvenement, LoggerInterface $logger): array
    {
        $typeSupport   = strtoupper(trim($typeSupport));
        $typeEvenement = $typeEvenement !== null ? trim($typeEvenement) : null;

        $conn = $this->getEntityManager()->getConnection();

        $sql = 'EXEC ps_PlanningAffichageConfigSelect
            @IdPersonnel = :IdPersonnel,
            @TypeSupport = :TypeSupport,
            @TypeEvenement = :TypeEvenement';

        $params = [
            'IdPersonnel'   => $idPersonnel,
            'TypeSupport'   => $typeSupport,
            'TypeEvenement' => $typeEvenement ?: null
        ];

        $result = $conn->executeQuery($sql, $params)->fetchAllAssociative();

        $availableFields = [];
        $gridLimits = [];
        $rawConfigsByEvent = [];

        foreach ($result as $row) {
            $codeChamp = trim((string)$row['CodeChamp']);

            $champBase = [
                'code'                => $codeChamp,
                'estCaractereSpecial' => (bool)$row['EstCaractereSpecialPlanningAffichageChamps'],
                'libelle'             => trim((string)$row['Libelle'])
            ];

            if (!isset($availableFields[$codeChamp])) {
                $availableFields[$codeChamp] = $champBase;
            }

            // trim() indispensable si les colonnes SQL sont en CHAR/NCHAR
            $zone  = $row['ZoneAffichage'] !== null ? trim((string)$row['ZoneAffichage']) : null;
            $event = $row['TypeEvenement'] !== null ? trim((string)$row['TypeEvenement']) : null;
            $ligne = $row['Ligne'] !== null ? (int)$row['Ligne'] : null;

            if ($zone !== null && !isset($gridLimits[$zone])) {
                $gridLimits[$zone] = [
                    'ligneMax'    => (int)$row['LigneMax'],
                    'positionMax' => (int)$row['PositionMax']
                ];
            }

            if ($zone !== null && $event !== null && $ligne !== null) {
                if ($zone === 'Mobile_primary') {
                    $rawConfigsByEvent[$event]['primaryFields'][$ligne][] = $champBase;
                } elseif ($zone === 'Mobile_secondary') {
                    $rawConfigsByEvent[$event]['secondaryFields'][$ligne][] = $champBase;
                } elseif ($zone === 'PC') {
                    $rawConfigsByEvent[$event]['pcFields'][$ligne][] = $champBase;
                }
            }
        }

        // Limites finales garanties après parcours complet des données
        $defaultLimits = [
            'Mobile_primary'   => $gridLimits['Mobile_primary']   ?? ['ligneMax' => 5, 'positionMax' => 3],
            'Mobile_secondary' => $gridLimits['Mobile_secondary'] ?? ['ligneMax' => 5, 'positionMax' => 2],
            'PC'               => $gridLimits['PC']               ?? ['ligneMax' => 2, 'positionMax' => 3],
        ];

        // Construction propre des configurations finales
        $configsByEvent = [];
        foreach ($rawConfigsByEvent as $event => $zones) {
            $configsByEvent[$event] = $this->createEmptyEventConfig($typeSupport, $defaultLimits);

            if ($typeSupport === 'MOBILE') {
                $configsByEvent[$event]['primaryFields']['lignes']   = array_values($zones['primaryFields'] ?? []);
                $configsByEvent[$event]['secondaryFields']['lignes'] = array_values($zones['secondaryFields'] ?? []);
            } else {
                $configsByEvent[$event]['pcFields']['lignes']        = array_values($zones['pcFields'] ?? []);
            }
        }

        return [
            'typeSupport'     => $typeSupport,
            'availableFields' => array_values($availableFields),
            'limits'          => $typeSupport === 'MOBILE'
                ? [
                    'Mobile_primary'   => $defaultLimits['Mobile_primary'],
                    'Mobile_secondary' => $defaultLimits['Mobile_secondary']
                ]
                : [
                    'PC' => $defaultLimits['PC']
                ],
            'configs'         => ($typeEvenement !== null && $typeEvenement !== '')
                ? ($configsByEvent[$typeEvenement] ?? $this->createEmptyEventConfig($typeSupport, $defaultLimits))
                : $configsByEvent
        ];
    }

    private function createEmptyEventConfig(string $typeSupport, array $limits): array
    {
        if ($typeSupport === 'MOBILE') {
            return [
                'primaryFields' => [
                    'ligneMax'    => $limits['Mobile_primary']['ligneMax'] ?? 5,
                    'positionMax' => $limits['Mobile_primary']['positionMax'] ?? 3,
                    'lignes'      => []
                ],
                'secondaryFields' => [
                    'ligneMax'    => $limits['Mobile_secondary']['ligneMax'] ?? 5,
                    'positionMax' => $limits['Mobile_secondary']['positionMax'] ?? 2,
                    'lignes'      => []
                ]
            ];
        }

        return [
            'pcFields' => [
                'ligneMax'    => $limits['PC']['ligneMax'] ?? 2,
                'positionMax' => $limits['PC']['positionMax'] ?? 3,
                'lignes'      => []
            ]
        ];
    }


    /**
     * @throws Exception
     */
    public function saveAffichageSettings(int $idPersonnel, string $typeEvenement, string $jsonPayload, string $typeSupport, LoggerInterface $logger): int
    {
        $conn = $this->getEntityManager()->getConnection();

        $sql = 'EXEC ps_PlanningAffichageConfigUpdateInsert @IdPersonnel = :IdPersonnel, @JsonPayload = :JsonPayload, @TypeSupport = :TypeSupport, @TypeEvenement = :TypeEvenement';
        $params = [
            'IdPersonnel' => $idPersonnel,
            'TypeSupport' => $typeSupport,
            'TypeEvenement' => $typeEvenement,
            'JsonPayload' => $jsonPayload
        ];

        $conn->executeStatement($sql, $params);

        $logger->info('Sauvegarde de la configuration mobile réussie', [
            'idPersonnel' => $idPersonnel
        ]);

        return 0;
    }

    public function getLastPosition(int $idPlaninng, int $idPersonnel): array
    {
        $conn = $this->getEntityManager()->getConnection();

        $sql = 'EXEC ps_PlanningDernierePositionSelect @IdPersonnel = :IdPersonnel, @IdPlanning = :IdPlanning';
        $params = [
            'IdPersonnel' => $idPersonnel,
            'IdPlanning' => $idPlaninng
        ];
        $result = $conn->executeQuery($sql, $params)->fetchAssociative();

        return $result;
    }

    public function setPosition(int $idPlaninng, int $idPersonnel, int $date, LoggerInterface $logger): int
    {
        $logger->info('Début de la sauvegarde de la position mobile', [
            'idPersonnel' => $idPersonnel
        ]);

        $timezone = new \DateTimeZone('Europe/Paris');

        $date = new \DateTime()->setTimestamp((int)($date / 1000))->setTimezone($timezone);

        $conn = $this->getEntityManager()->getConnection();

        $sql = 'EXEC ps_PlanningDernierePositionUpdate @IdPersonnel = :IdPersonnel, @IdPlanning = :IdPlanning, @Date = :Date';
        $params = [
            'IdPersonnel' => $idPersonnel,
            'IdPlanning' => $idPlaninng,
            'Date' => $date
        ];

        $conn->executeStatement($sql, $params);

        $logger->info('Sauvegarde de la position mobile réussie', [
            'idPersonnel' => $idPersonnel
        ]);

        return 0;
    }

    public function getChantierLastVue(Session $user, float|int|string|null $idPlanning)
    {
        $conn = $this->getEntityManager()->getConnection();
        $idPersonnel = $user->getIdpersonnel();

        $sqlPref = 'EXEC ps_ParametreSelect @IdParametre = \'TableauChantier.DerniereVue\', @IdPersonnel = :IdPersonnel, @Mode = 2';
        $prefResult = $conn->executeQuery($sqlPref, ['IdPersonnel' => $idPersonnel])->fetchAssociative();


        // 2. Si une préférence est trouvée, on vérifie qu'elle existe toujours
        if ($prefResult && isset($prefResult['ValeurParametre'])) {
            $sqlCheck = 'SELECT IdPlanningChantierVue FROM PlanningChantierVue WHERE IdPlanningChantierVue = :idPlanningVue';
            $existingVue = $conn->executeQuery($sqlCheck, ['idPlanningVue' => $prefResult['ValeurParametre']])->fetchAssociative();
            // Si elle existe, on retourne directement le résultat
            if ($existingVue) {
                return $existingVue;
            }
        }

        $sqlCheck = 'SELECT ValeurParametre AS idPlanningChantierVue FROM Parametre WHERE IdParametre = \'Planning.VueChantierGeneral\'';
        $idVueDefault = $conn->executeQuery($sqlCheck)->fetchAssociative();

        return $idVueDefault;

    }

    public function getChantierVue(Session $user, int $id, LoggerInterface $logger, $viewType)
    {
        $conn = $this->getEntityManager()->getConnection();

        $sql = 'EXEC ps_PlanningChantierVueSelect @IdPersonnel = :IdPersonnel, @IdPlanningChantierVue = :IdPlanningChantierVue, @ClePage = :ViewType';
        $params = [
            'IdPlanningChantierVue' => $id,
            'IdPersonnel' => $user->getIdpersonnel(),
            'ViewType' => $viewType
        ];

        $result = $conn->executeQuery($sql, $params)->fetchAllAssociative();

        if (!$result) {
            throw new NotFoundHttpException('Aucune vue chantier trouvée pour cet ID: ' . $id);
        }


        $sql = '
                SELECT S.Id, S.Nom
                FROM PlanningChantierVueAttribution
                LEFT JOIN v_Personnel S ON S.Id = PlanningChantierVueAttribution.IdSession
                WHERE IdPlanningChantierVue =  :IdPlanningVue /*AND S.Actif = 1*/
                    ';
        $params = [
            'IdPlanningVue' => $id,
        ];
        $utilisateursAutorises = $conn->executeQuery($sql, $params)->fetchAllAssociative();

        return ['planningChantierVue' => $this->structuredChantierVue($result), 'utilisateursAutorises' => $utilisateursAutorises];
    }

    public function createChantierVue(mixed $planningVue, mixed $utilisateursAutorises, string $idPlanning, int $getIdpersonnel, LoggerInterface $logger)
    {
        $conn = $this->getEntityManager()->getConnection();

        $logger->debug('Création de la vue chantier avec les données: ' . json_encode($planningVue) . ', filtres: ' . json_encode($planningVue['filtres']) . ', utilisateurs: ' . json_encode($utilisateursAutorises));

        $sql = 'EXEC ps_PlanningChantierVueUpdateInsert
            @IdPlanning = :IdPlanning,
            @IdSession = :IdSession,
            @LibellePlanningVue = :LibellePlanningVue,
            @DescriptionPlanningVue = :DescriptionPlanningVue,
            @FiltresJSON = :FiltresJSON,
            @JsonUtilisateurs = :JsonUtilisateurs,
            @IdPlanningImage = :IdPlanningImage,
            @JsonColonnes = :JsonColonnes';

        $jsonUsers = json_encode($utilisateursAutorises);
        $jsonFiltres = json_encode($planningVue['filtres'] ?? []);
        $jsonColonnes = json_encode($planningVue['ChantierColonnes'] ?? []);

        $params = [
            'IdPlanning' => $idPlanning,
            'IdSession' => $getIdpersonnel,
            'LibellePlanningVue' => $planningVue['LibellePlanningVue'],
            'FiltresJSON' => $jsonFiltres,
            'JsonUtilisateurs' => $jsonUsers,
            'DescriptionPlanningVue' => $planningVue['DescriptionPlanningVue'] ?? '',
            'IdPlanningImage' => $planningVue['IdPlanningImage'] ?? null,
            'JsonColonnes' => $jsonColonnes
        ];

        $result = $conn->executeQuery($sql, $params)->fetchAllAssociative();
        $logger->debug('Résultat de la création de la vue chantier: ' . json_encode($result));

        if ($result === false) {
            throw new \RuntimeException("La création de la vue chantier a échoué (aucun retour de la procédure).");
        }

        return $this->structuredChantierVue($result);
    }

    public function getChantierConfigUser(int $userId, float|bool|int|string|null $IdPlanning, LoggerInterface $logger): array
    {

        $conn = $this->getEntityManager()->getConnection();
        $sql = 'EXEC ps_PlanningChantierVueSelect @IdPersonnel = :IdPersonnel';
        $params = [
            'IdPersonnel' => $userId,
        ];

        $result = $conn->executeQuery($sql, $params)->fetchAllAssociative();

        $vues = [];

        foreach ($result as $row) {
            $vueId = (int)$row['IdPlanningChantierVue'];

            // Initialisation de la vue lors de la première rencontre de son ID
            if (!isset($vues[$vueId])) {
                $vues[$vueId] = (object)[
                    'id' => $vueId,
                    'libelle' => $row['LibellePlanningVue'],
                    'filtres' => json_decode($row['FiltresJSON'] ?? '[]', true),
                    'colonnes' => [],
                    'isLocked' => (bool)$row['IsLocked'],
                    'isPrivate' => (bool)$row['IsPrivate']
                ];
            }

            // Ajout de la colonne si elle existe (LEFT JOIN peut renvoyer NULL)
            if (!empty($row['PlanningVueColonneCodeColonne'])) {
                $vues[$vueId]->colonnes[] = (object)[
                    'code' => $row['PlanningVueColonneCodeColonne'],
                    'ordre' => (int)$row['Ordre']
                ];
            }
        }

        // Réindexation numérique simple (0, 1, 2...)
        $listeDesVues = array_values($vues);

        return [
            'vues' => $listeDesVues,
            'hasFiltres' => (bool)($result[0]['HasFiltres'] ?? false),
        ];
    }

    public function setChantierVue(int $idPlanningVue, mixed $planningVue, mixed $utilisateursAutorises, string $idPlanning, int $getIdpersonnel, LoggerInterface $logger)
    {

        $conn = $this->getEntityManager()->getConnection();

        $logger->debug('Mise à jour de la vue chantier avec les données: ' . json_encode($planningVue) . ', utilisateurs: ' . json_encode($utilisateursAutorises));

        $sql = 'EXEC ps_PlanningChantierVueUpdateInsert
            @IdPlanningVue = :IdPlanningChantierVue,
            @IdPlanning = :IdPlanning,
            @IdSession = :IdSession,
            @LibellePlanningVue = :LibellePlanningVue,
            @DescriptionPlanningVue = :DescriptionPlanningVue,
            @FiltresJSON = :FiltresJSON,
            @JsonUtilisateurs = :JsonUtilisateurs,
            @IdPlanningImage = :IdPlanningImage,
            @JsonColonnes = :JsonColonnes';

        $jsonUsers = json_encode($utilisateursAutorises);
        $jsonFiltres = json_encode($planningVue['filtres'] ?? []);
        $jsonColonnes = json_encode($planningVue['ChantierColonnes'] ?? []);


        $params = [
            'IdPlanningChantierVue' => $idPlanningVue,
            'IdPlanning' => $idPlanning,
            'IdSession' => $getIdpersonnel,
            'LibellePlanningVue' => $planningVue['LibellePlanningVue'],
            'FiltresJSON' => $jsonFiltres,
            'JsonUtilisateurs' => $jsonUsers,
            'DescriptionPlanningVue' => $planningVue['DescriptionPlanningVue'] ?? '',
            'IdPlanningImage' => $planningVue['IdPlanningImage'] ?? null,
            'JsonColonnes' => $jsonColonnes
        ];

        $result = $conn->executeQuery($sql, $params)->fetchAllAssociative();
        $logger->debug('Résultat de la mise à jour de la vue chantier: ' . json_encode($result));

        if ($result === false) {
            throw new \RuntimeException("La mise à jour de la vue chantier a échoué (aucun retour de la procédure).");
        }


        return $this->structuredChantierVue($result);

    }

    /**
     * @param $result
     * @return object
     */
    private function structuredChantierVue($result): array
    {
        $firstRow = $result[0];

        $vueObjet = [
            'id' => (int)$firstRow['IdPlanningChantierVue'],
            'libelle' => $firstRow['LibellePlanningVue'],
            'filtres' => json_decode($firstRow['FiltresJSON'], true),
            'colonnes' => [],
            'isLocked' => (bool)$firstRow['IsLocked']
        ];

        // 3. Agrégation des colonnes
        foreach ($result as $row) {
            if (!empty($row['PlanningVueColonneCodeColonne'])) {
                $vueObjet['colonnes'][] = [
                    'code' => $row['PlanningVueColonneCodeColonne'],
                    'ordre' => (int)$row['Ordre']
                ];

            }
        }

        return $vueObjet;
    }

    public function setLastChantierVue(Session $user, float|int|string $idVue)
    {
        $sql = 'EXEC ps_ParametreSessionInsertUpdate @IdParametre = \'TableauChantier.DerniereVue\', @IdPersonnel = :IdPersonnel, @ValeurParametreSession = :ValeurParametreSession';
        $conn = $this->getEntityManager()->getConnection();

        $conn->executeQuery($sql, [
            'IdPersonnel' => $user->getIdpersonnel(),
            'ValeurParametreSession' => $idVue,
        ]);
    }

    public function deleteChantierVue(int $id, LoggerInterface $logger)
    {
        $conn = $this->getEntityManager()->getConnection();
        $sql = 'EXEC ps_PlanningChantierVueDelete @IdPlanningChantierVue = :IdPlanningChantierVue';
        $params = [
            'IdPlanningChantierVue' => $id,
        ];

        $result = $conn->fetchAssociative($sql, $params);

        if (!$result) throw new \RuntimeException("Erreur lors de la suppression de la vue chantier (ID : $id). Aucune réponse de la procédure stockée.", 500);

        $nbLignes = $result['LignesAffectees'];

        if ($nbLignes === 0) {
            $logger->warning("Aucune vue chantier n'a été supprimée (ID introuvable : $id)");
            return [];
        } else {
            $logger->info("$nbLignes vue(s) chantier supprimée(s) avec succès.");

            return ['message' => 'Vue chantier supprimée avec succès.'];
        }
    }

    public function getAvailableColumns(mixed $viewType, LoggerInterface $logger)
    {
        $conn = $this->getEntityManager()->getConnection();

        $sql = 'EXEC ps_PlanningChantierVueColonneSelect @ClePage = :ViewType';
        $params = [
            'ViewType' => $viewType,
        ];

        $result = $conn->executeQuery($sql, $params)->fetchAllAssociative();

        if (!$result) {
            throw new NotFoundHttpException('Aucune colonne disponible pour le type de vue: ' . $viewType);
        }

        return $result;
    }

    public function getAvailableYears()
    {
        $conn = $this->getEntityManager()->getConnection();

        $sql = 'SELECT DISTINCT(YEAR(DatePlanningJourNontravaille)) AS Annee FROM PlanningJourNontravaille ORDER BY Annee DESC';
        $result = $conn->executeQuery($sql)->fetchAllAssociative();

        if (!$result) {
            throw new NotFoundHttpException('Aucune année disponible pour les événements.');
        }

        $anneesDisponibles = [];
        foreach ($result as $row) {
            $anneesDisponibles[] = (int)$row['Annee'];
        }

        return $anneesDisponibles;
    }

    public function setDate(int $id, array $data, LoggerInterface $logger)
    {
        $conn = $this->getEntityManager()->getConnection();

        $sql = 'EXEC ps_PlanningJourNontravailleUpdateInsert @IdPlanningJourNontravaille = :IdPlanningJourNontravaille, @DatePlanningJourNontravaille = :DatePlanningJourNontravaille, @TypeJourCode = :TypePlanningJourNontravaille';
        $params = [
            'IdPlanningJourNontravaille' => $id,
            'DatePlanningJourNontravaille' => $data['nonWorkingDate'],
            'TypePlanningJourNontravaille' => $data['typeJourCode'],
        ];

        $result = $conn->executeQuery($sql, $params)->fetchAssociative();

        return $result;
    }

    public function getSettingsDefault()
    {
        $conn = $this->getEntityManager()->getConnection();

        $sql = '
                SELECT IdParametre,ValeurParametre
                FROM Parametre
                WHERE IdParametre = \'Planning.CouleurBordureParDefaut\'
                    OR IdParametre = \'Planning.CouleurFondParDefaut\'
                    OR IdParametre = \'Planning.CouleurTexteParDefaut\'
                    OR IdParametre = \'Planning.ImageParDefaut\'
                ORDER BY IdParametre';
        $result = $conn->executeQuery($sql)->fetchAllAssociative();

        $structuredResult = [];
        foreach ($result as $row) {
            $row['IdParametre'] = str_replace('Planning.', '', $row['IdParametre']);
            if ($row['IdParametre'] === 'ImageParDefaut' && $row['ValeurParametre'] !== null) {
                $baseImageUrl = $this->router->generate('api_serve_image_file', ['id' => 999999], UrlGeneratorInterface::ABSOLUTE_PATH);
                $baseImageUrl = str_replace('999999', '', $baseImageUrl);

                $structuredResult[$row['IdParametre']] = [
                    'image' => $baseImageUrl . $row['ValeurParametre'],
                    'id' => $row['ValeurParametre']
                ];
            } else {
                $structuredResult[$row['IdParametre']] = $row['ValeurParametre'] ?? '';
            }
        }

        return $structuredResult;

    }

    public function setDisplaySettings(array $data, LoggerInterface $logger)
    {
        $conn = $this->getEntityManager()->getConnection();

        $conn->transactional(function ($conn) use ($data, $logger) {

            foreach ($data as $key => $value) {
                $paramKey = 'Planning.' . $key;
                $sql = '
                    UPDATE Parametre
                    SET ValeurParametre = :ValeurParametre
                    WHERE IdParametre = :IdParametre';
                $params = [
                    'IdParametre' => $paramKey,
                    'ValeurParametre' => $value,
                ];
                $conn->executeQuery($sql, $params);
                $logger->info("Mise à jour du paramètre '$paramKey' avec la valeur '$value'.");
            }

        });
        return ['message' => 'Paramètres de configuration mis à jour avec succès.'];
    }

}

