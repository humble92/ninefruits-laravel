# 28. Intégration LMS

Menu : **Intégration LMS > Plateformes LMS**, **Liens de cours**, **Journaux de synchronisation** (autorisation `Gérer les plateformes LMS, les liens et la synchronisation` ; par défaut : Affaires pédagogiques, en plus d’Administrateur système et de Scolarité). Les enseignants utilisent les liens LMS sous **Mes enseignements** et dans le détail du groupe, ainsi que **Charger les scores depuis le LMS** sur l’écran de saisie des notes. Le chargement obéit aux mêmes conditions que la saisie des notes (enseignants pendant la période de saisie des notes, personnel dans son périmètre de gestion des `Notes`).

Les informations destinées aux développeurs se trouvent dans le [guide d’intégration LMS](../../../lms-integration-guide.md).

## Ce qui va où

| SIS → LMS | Quand |
|---|---|
| Groupe (création du cours) + enseignants | Lorsque le groupe est **publié**, et avec `lms:sync` |
| Inscription confirmée → inscription au cours | Immédiatement lors de l’inscription, de l’attribution d’une place depuis la liste d’attente ou de l’inscription par le personnel |
| Désinscription ou abandon → désinscription du cours | Immédiatement |
| Rapprochement complet | Chaque jour à 02:30 (`lms:reconcile`) |

| LMS → SIS | Quand |
|---|---|
| Scores finaux (brouillon) | Lorsque l’enseignant clique sur **Charger les scores depuis le LMS** sur l’écran de saisie des notes. L’enregistrement et la soumission sont faits par l’enseignant |

Les notes définitives ne sont pas envoyées au LMS. Les supports de cours, devoirs et quiz se trouvent dans le LMS.

## Plateformes

Les **Plateformes LMS** comportent les champs suivants.

- Code, nom, pilote, URL de base.
- Identifiants : clé/valeur. Stockés chiffrés ; laissés vides lors de la modification, les valeurs existantes sont conservées.
- Options : clé/valeur. Réglages du pilote.
- Active, synchroniser les listes d’étudiants, récupérer les scores finaux.

| Pilote | Identifiants | Options obligatoires |
|---|---|---|
| **Aucun (enregistrement seul)** | Aucun | Aucune |
| **Moodle** | `token` (jeton de service web) | Aucune (`category_id` et autres facultatifs) |
| **Open edX** | `client_id`, `client_secret` | `org`, `studio_url` |
| **D2L Brightspace** | `client_id`, `private_key` (clé privée RSA au format PEM), `key_id` facultatif | `course_template_id`, `user_role_id`, `role_instructor`, `role_student` |
| **Blackboard Learn** | `key`, `secret` | Aucune (`data_source_id` recommandé) |
| **Canvas LMS** | `token` (jeton d’accès administrateur) | Aucune (`account_id` recommandé) |

- **Aucun (enregistrement seul)** : n’appelle rien et enregistre ce qui serait envoyé. À utiliser pour vérifier le flux ou pour des démonstrations avant l’intégration. La plateforme `DEMO` des données de démonstration l’utilise.
- Les autres pilotes appellent directement l’API REST du LMS concerné. Les cours sont créés avec le code `{période}-{matière}-{groupe}`. Les utilisateurs sont d’abord recherchés parmi les comptes existants par leur adresse e-mail de l’établissement, et ne sont créés que s’ils n’existent pas.
- Ce qu’il faut préparer dans chaque LMS (compte de service, droits, émission des jetons) et la liste complète des options figurent à la section 4 du [guide d’intégration LMS](../../../lms-integration-guide.md). Les options de rôle s’écrivent avec un tiret bas, comme `role_student`.
- **D2L Brightspace** s’authentifie par une signature avec une clé privée. Collez tel quel le contenu du fichier PEM dans `private_key`. Même s’il se retrouve sur une seule ligne, le système rétablit les sauts de ligne. Lors de l’enregistrement de l’application dans Brightspace, saisissez `https://{adresse de ce système}/lms/{code de la plateforme}/jwks.json` comme URL JWKS. Cette adresse n’est accessible qu’une fois la plateforme enregistrée.
- L’activation de **Active** fait transiter immédiatement, à partir de ce moment, les publications de groupes et les changements d’inscription, et inclut la plateforme dans le rapprochement nocturne. Il est conseillé d’essayer d’abord **Synchroniser à nouveau** avec un seul groupe sur une instance de test avant de l’activer.

## Liens de cours et journaux de synchronisation

- **Liens de cours** : quel groupe est lié à quel cours de la plateforme (identifiant, URL), statut (En attente/Lié/Échec), dernière synchronisation et erreur. **Synchroniser à nouveau** pousse à nouveau le groupe, les enseignants et la liste des étudiants.
- **Journaux de synchronisation** : résultat et message par étape (cours, ajout et retrait de membre, récupération des scores, rapprochement). C’est ici qu’il faut chercher la cause d’un échec.
- Commandes : `lms:sync {platform} --term={term}` (envoi complet, `--dry-run`), `lms:reconcile` (rapprochement).

## Portail

- Le lien vers le cours de la plateforme est affiché dans le détail du cours pour les étudiants et les enseignants, ainsi que dans la liste **Mes enseignements** de l’enseignant (groupes liés uniquement).
- Saisie des notes : lorsque **Récupérer les scores finaux** est activé pour la plateforme et que le groupe est lié, le bouton **Charger les scores depuis le LMS** apparaît. Il ne fait que remplir la colonne des scores et n’enregistre rien.

## Questions fréquentes

- **Un étudiant manque dans le LMS.** L’étudiant doit avoir un compte (utilisateur) pour être synchronisé. S’il n’en a pas, invitez-le ([chapitre 14](14-merge-and-invitations.md)) ; le rapprochement suivant l’ajoutera.
- **Une synchronisation reste en échec.** Lisez le message dans le journal de synchronisation.
  - Avec `Credential [...] is missing` ou `Option [...] is missing`, renseignez l’identifiant ou l’option en question.
  - Avec `HTTP 401` ou `403`, le jeton a expiré ou les droits sont insuffisants.
  - Après avoir corrigé les valeurs, cliquez sur **Synchroniser à nouveau**.
- **L’inscription d’un étudiant a été annulée, mais il reste dans Canvas.** Par défaut, Canvas « termine » (conclude) l’inscription et conserve les scores. Les étudiants dont l’inscription est terminée disparaissent de la liste du cours. Pour supprimer complètement l’inscription, utilisez l’option `unenroll_task=delete`.
- **Nous avons changé de plateforme.** Créez la nouvelle plateforme et désactivez Active sur l’ancienne. Les liens sont créés séparément pour chaque plateforme.
