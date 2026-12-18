# OpsPanel

**Interface web d'administration locale d'un serveur Linux**  
Projet pédagogique **BTS SIO, option SLAM**, dans le contexte fictif d'EXPERTY.

> **État du projet : prototype partiel.** Le socle décrit ici n'implémente pas encore l'ensemble du cahier des charges. Il doit être testé sur une machine virtuelle isolée, et non déployé en production.

## Sommaire

- [Présentation](#présentation)
- [Spécifications fonctionnelles](#spécifications-fonctionnelles)
- [Architecture et sécurité](#architecture-et-sécurité)
- [Prérequis](#prérequis)
- [Installation](#installation)
- [Utilisation](#utilisation)
- [Vérifications et tests](#vérifications-et-tests)
- [Limites et travaux restants](#limites-et-travaux-restants)
- [Crédits et transparence](#crédits-et-transparence)

## Présentation

OpsPanel vise à déléguer des opérations d'administration d'un **seul serveur Linux**, sans communiquer le mot de passe `root`. Le serveur cible est celui qui héberge l'application, dans une VM VMware Workstation Pro nommée `SRV-OPS01` (Debian ou Ubuntu Server).

Le périmètre exclut l'administration distante, les annuaires d'entreprise et toute action privilégiée sur l'application de paie historique, ses fichiers, sa base ou son service.

### Technologies

- Apache 2, PHP 8.2 ou supérieur, Symfony 7.4 et Twig ;
- Bootstrap 5.3 et Font Awesome 7.3.1 pour l'interface ;
- MariaDB pour les comptes **OpsPanel**, rôles et audits ;
- Bash et `sudo` pour des opérations Linux strictement autorisées ;
- Composer et Git pour les dépendances et le versionnement.

Les comptes **Linux** restent dans le système et ne sont pas stockés dans MariaDB.

## Spécifications fonctionnelles

| Fonction | Attendu par le cahier des charges | État du socle fourni |
|---|---|---|
| F1 : authentification | Connexion, déconnexion, rôles, CSRF, session sécurisée, mode administrateur temporaire | Connexion/déconnexion et vérification simple des rôles ; mode temporaire absent |
| F2 : comptes Linux | Création, suppression, réinitialisation, groupes, contrôles UID | Création et script de réinitialisation ; autres opérations absentes |
| F3 : tableau de bord | Charge, mémoire disponible, partitions, uptime, utilisateurs connectés, top 20 processus, arrêt contrôlé | Charge, mémoire, partition racine et uptime uniquement |
| F4 : fichiers | Accès sous l'UID Linux authentifié, confinement au dossier autorisé, écriture atomique | Non implémenté |
| F5 : invite de commande | Exécution non privilégiée sous le compte Linux, limites de temps et sortie, audit | Non implémenté |
| F6 : audit | Événements en base **et** journal système, filtres et pagination | Écriture initiale et affichage des 100 dernières entrées ; durcissement à faire |

### Rôles

| Rôle | Droits attendus |
|---|---|
| **Administrateur** | Toutes les opérations autorisées par le périmètre, dont suppression de comptes, changement de groupe principal, arrêt de processus et consultation de l'audit ; opérations sensibles après réauthentification temporaire |
| **Alternant** | Création de comptes, réinitialisation de mots de passe, fichiers selon ses droits Linux, tableau de bord et invite sous sa propre identité |
| **Utilisateur** | Consultation de son dossier et changement de son propre mot de passe |

Le contrôle des droits doit être réalisé **côté serveur pour chaque route**, jamais uniquement par le masquage de liens.

## Architecture et sécurité

Arborescence indicative du socle :

```text
/var/www/opspanel/
├── bin/console                 # Ajouté manuellement lors de l'installation
├── config/
│   ├── bundles.php
│   ├── packages/
│   └── routes.yaml
├── deploy/
│   ├── opspanel.conf
│   └── opspanel-sudoers
├── public/index.php            # Seul point d'entrée HTTP
├── scripts/
│   ├── create-user
│   └── reset-password
├── sql/opspanel.sql
├── src/
│   ├── Controller/PanelController.php
│   └── Kernel.php
├── templates/
├── composer.json
└── .env.local                  # Secret local, jamais versionné
```

Apache sert uniquement `/var/www/opspanel/public`, sous l'identité `www-data`, **jamais root**. Les opérations privilégiées passent par des scripts individuels appartenant à `root`, explicitement autorisés dans `sudoers`. Les paramètres doivent être validés par listes blanches et les mots de passe transmis sur l'entrée standard, jamais dans les arguments ou les journaux.

Les accès aux fichiers et l'invite de commande devront, lorsqu'ils seront développés, s'exécuter sous l'identité Linux authentifiée. Le noyau doit appliquer les permissions. Les chemins doivent être résolus et contrôlés contre la traversée de répertoire et les liens symboliques.

**Mesures supplémentaires requises avant toute exposition réseau :** HTTPS, cookies sécurisés, politique de session, authentification Linux réelle, protection des services système, journal système inaccessible en modification à `www-data`, limitation des commandes et tests d'injection.

## Prérequis

Sur une VM Debian/Ubuntu Server isolée :

```bash
sudo apt update
sudo apt install -y \
  apache2 libapache2-mod-php php php-cli php-common php-mysql \
  php-xml php-mbstring php-intl php-curl php-zip \
  mariadb-server mariadb-client composer sudo unzip git
```

Vérifier que PHP est en version **8.2 ou supérieure** :

```bash
php -v
composer --version
sudo systemctl enable --now apache2 mariadb
```

La version PHP fournie par APT dépend de la distribution. Une version récente et corrigée de Composer 2 est recommandée.

## Installation

### 1. Placer le projet

Déposer les fichiers du dépôt dans `/var/www/opspanel`. Le dossier `public` doit être le seul répertoire accessible depuis le web.

```bash
cd /var/www/opspanel
composer validate
composer install
```

Pour ce socle assemblé manuellement, s'assurer que les composants suivants sont présents, en restant sur Symfony 7.4 :

```bash
composer require \
  symfony/console:'^7.4' \
  symfony/yaml:'^7.4' \
  symfony/twig-bridge:'^7.4' \
  symfony/security-core:'^7.4' \
  symfony/password-hasher:'^7.4' -W
```

> Une installation normale doit ensuite utiliser le `composer.lock` versionné et `composer install`. La commande `require` ci-dessus sert à corriger le socle initial si ces dépendances manquent ; ne pas l'exécuter systématiquement sur un dépôt déjà stabilisé.

### 2. Console Symfony

Si `bin/console` n'existe pas, créer le dossier `bin`, puis le fichier `bin/console` :

```php
#!/usr/bin/env php
<?php

use App\Kernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__) . '/vendor/autoload.php';
(new Dotenv())->bootEnv(dirname(__DIR__) . '/.env');

$kernel = new Kernel(
    $_SERVER['APP_ENV'] ?? 'dev',
    (bool) ($_SERVER['APP_DEBUG'] ?? true)
);

(new Application($kernel))->run();
```

```bash
chmod +x bin/console
```

### 3. Variables d'environnement

Créer `/var/www/opspanel/.env.local`, avec des valeurs propres à la VM :

```dotenv
APP_ENV=dev
APP_DEBUG=1
APP_SECRET=REMPLACER_PAR_UN_SECRET_ALEATOIRE
DEFAULT_URI=http://opspanel.local
DATABASE_URL="mysql:host=127.0.0.1;dbname=opspanel;charset=utf8mb4"
```

Générer un secret :

```bash
php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'
```

**Attention :** dans le contrôleur prototype, `DATABASE_URL` est un **DSN PDO**, pas une URL Doctrine. Le constructeur PDO actuel ne transmet pas les identifiants SQL. Il faut adapter `PanelController::db()` pour lire un utilisateur et un mot de passe MariaDB depuis des variables locales protégées avant de pouvoir se connecter avec un compte SQL dédié.

Ne jamais committer `.env.local`, un mot de passe ou une empreinte réelle de compte.

### 4. Base MariaDB

Importer le schéma :

```bash
sudo mariadb < sql/opspanel.sql
```

Ou depuis phpMyAdmin, sélectionner l'onglet **Importer** et choisir `sql/opspanel.sql`.

Le schéma contient :

- `roles` : les trois rôles, dans une table distincte ;
- `users` : identifiant, empreinte `password_hash`, rôle, identifiant Linux associé, état actif ;
- `audit_log` : acteur, action, cible, résultat, adresse IP et date.

Créer un compte SQL dédié, avec un secret choisi localement :

```sql
CREATE USER 'opspanel_app'@'localhost' IDENTIFIED BY 'REMPLACER_PAR_UN_SECRET_FORT';
GRANT SELECT, INSERT, UPDATE ON opspanel.* TO 'opspanel_app'@'localhost';
```

Adapter ensuite la connexion PDO pour utiliser ces identifiants. Le compte applicatif ne doit pas avoir de privilèges `CREATE`, `ALTER` ou `DROP`.

#### Créer le premier compte OpsPanel

Générer une empreinte PHP sans faire figurer le mot de passe dans la commande :

```bash
php -r 'echo "Mot de passe : "; system("stty -echo"); try { $p = rtrim(fgets(STDIN), "\r\n"); } finally { system("stty echo"); echo PHP_EOL; } echo password_hash($p, PASSWORD_DEFAULT), PHP_EOL;'
```

Puis, dans MariaDB :

```sql
USE opspanel;
INSERT INTO users (login, password_hash, role_id, linux_login, active)
VALUES ('admin', 'COLLER_ICI_LE_HASH', 1, 'admin', 1);
```

Les rôles sont identifiés par `1` (Administrateur), `2` (Alternant) et `3` (Utilisateur). L'insertion SQL ne crée **pas** de compte Linux. Le champ `linux_login` doit correspondre à un compte Linux existant si une association est nécessaire.

### 5. Apache

Copier `deploy/opspanel.conf` vers `/etc/apache2/sites-available/opspanel.conf`. Le VirtualHost doit notamment contenir :

```apache
<VirtualHost *:80>
    ServerName opspanel.local
    DocumentRoot /var/www/opspanel/public

    <Directory /var/www/opspanel/public>
        Options -Indexes -MultiViews +FollowSymLinks
        AllowOverride None
        Require all granted
        FallbackResource /index.php
    </Directory>

    ErrorLog ${APACHE_LOG_DIR}/opspanel-error.log
    CustomLog ${APACHE_LOG_DIR}/opspanel-access.log combined
</VirtualHost>
```

Activer le site :

```bash
sudo cp deploy/opspanel.conf /etc/apache2/sites-available/opspanel.conf
sudo a2ensite opspanel.conf
sudo apache2ctl configtest
sudo systemctl reload apache2
```

Configurer la résolution de `opspanel.local` sur le poste client, par DNS local ou fichier `hosts`. Le VirtualHost fourni est en HTTP pour le laboratoire : utiliser HTTPS avant toute exposition à d'autres utilisateurs.

### 6. Scripts Bash et sudoers

Créer le groupe et installer les scripts :

```bash
sudo groupadd -f opspanel-users
sudo install -d -o root -g root -m 755 /usr/local/libexec/opspanel
sudo install -o root -g root -m 750 scripts/create-user /usr/local/libexec/opspanel/create-user
sudo install -o root -g root -m 750 scripts/reset-password /usr/local/libexec/opspanel/reset-password
sudo install -o root -g root -m 440 deploy/opspanel-sudoers /etc/sudoers.d/opspanel
sudo visudo -cf /etc/sudoers.d/opspanel
```

Le fichier `sudoers` du socle contient :

```sudoers
www-data ALL=(root) NOPASSWD: /usr/local/libexec/opspanel/create-user, /usr/local/libexec/opspanel/reset-password
```

**Ne jamais** autoriser `www-data ALL=(ALL) NOPASSWD: ALL`. Les scripts doivent être protégés en écriture contre `www-data`. Vérifier également que les répertoires parents ne sont pas modifiables par ce compte.

### 7. Démarrage et contrôle

```bash
php bin/console --version
php bin/console cache:clear
php bin/console debug:router
sudo -u www-data sudo -l
```

Si la console signale `DEFAULT_URI` absent, vérifier `.env.local` et le chargement de Dotenv dans `bin/console`. En cas de cache Composer non inscriptible, définir `COMPOSER_CACHE_DIR` vers un répertoire appartenant à l'utilisateur qui exécute Composer, sans lancer Composer en root.

## Utilisation

### Se connecter

Ouvrir `http://opspanel.local/login`, puis saisir le login et le mot de passe du **compte OpsPanel** créé dans MariaDB. La connexion doit vérifier l'empreinte avec `password_verify()`. Utiliser le bouton de déconnexion pour terminer la session.

### Consulter le tableau de bord

La page `/` présente dans le socle la charge, la mémoire disponible, le taux d'occupation de `/` et le temps de fonctionnement. Elle ne fournit pas encore les partitions multiples, les utilisateurs connectés, les 20 processus les plus consommateurs ni l'arrêt des processus.

### Créer un compte Linux

La page `/accounts`, accessible aux rôles Administrateur et Alternant, propose un login, le groupe autorisé `opspanel-users` et un mot de passe initial d'au moins 12 caractères. La requête passe par le contrôleur, puis par le script privilégié. Les paramètres doivent respecter la liste blanche. Contrôler ensuite le résultat sur la VM :

```bash
getent passwd NOM_DU_COMPTE
id NOM_DU_COMPTE
```

### Consulter l'audit

La page `/audit` est réservée à l'Administrateur. Dans le prototype, elle affiche les 100 derniers événements, sans filtres ni pagination.

### Fonctions non disponibles

La gestion complète des groupes, la suppression des comptes, le gestionnaire de fichiers, l'invite de commande et l'arrêt des processus ne sont pas encore utilisables dans ce socle. Il ne faut pas les présenter comme opérationnels.

## Vérifications et tests

Effectuer les tests sur un **instantané de VM**, avec des comptes et fichiers de démonstration :

1. Vérifier que `www-data` ne peut pas obtenir un shell root via `sudo` et que seules les commandes autorisées sont listées.
2. Vérifier qu'un Alternant reçoit un refus sur `/audit` et qu'une tentative est journalisée.
3. Essayer des logins contenant des caractères de commande, des noms de comptes système et des paramètres hors liste blanche : aucune action Linux ne doit être réalisée.
4. Créer un compte de test, vérifier son UID (au moins 1000), son groupe et son dossier personnel.
5. Vérifier la transmission des mots de passe par l'entrée standard et leur absence des logs.
6. Comparer les données du tableau de bord aux informations de `/proc` et aux commandes système équivalentes.
7. Après développement des modules restants, tester les refus de traversée (`../`, chemin absolu, lien symbolique), les droits UID, les processus protégés et les limites de l'invite.
8. Vérifier que les événements d'audit existent à la fois en base et dans un journal système que `www-data` ne peut ni modifier ni effacer.

**Aucun résultat de test de bout en bout n'est revendiqué dans ce document.** Le cahier des charges prévoit également une démonstration d'injection sur un code volontairement naïf, suivie de sa neutralisation, et une réinstallation complète depuis un instantané vierge.

## Limites et travaux restants

- Terminer et tester la connexion PDO avec un compte SQL à privilèges limités.
- Ajouter le mode administrateur temporaire après ressaisie du mot de passe.
- Implémenter les opérations Linux manquantes et leurs scripts distincts, avec vérification du résultat.
- Développer le gestionnaire de fichiers et l'invite sous l'UID Linux authentifié, sans privilèges root.
- Compléter le tableau de bord et protéger explicitement les services critiques de la paie.
- Renforcer la journalisation double, la consultation paginée et les filtres.
- Ajouter les tests automatisés de sécurité, les protections HTTPS et une procédure de réinstallation validée.
- Vérifier les versions et la disponibilité réelle des ressources front-end, notamment Font Awesome 7.3.1 ; prévoir des assets locaux pour une VM hors ligne.

## Crédits et transparence

**Projet réalisé à l'aide d'un modèle de langage (LLM), sous la supervision de Gaspard RUAULT.**

L'assistance du LLM a notamment porté sur la génération initiale du code, des configurations, des scripts et de la documentation. **Gaspard RUAULT** a assuré la supervision du projet, les choix et les validations relevant de sa responsabilité. L'utilisation d'un LLM ne constitue pas une garantie de sécurité, de conformité ou de fonctionnement : chaque composant doit être relu, testé et validé avant utilisation.

Le projet s'appuie sur le cahier des charges pédagogique **« 3.2 SLAM - Projet OpsPanel »**, version 2026.1 du 21 septembre 2026, rédigé par Boris MALLICK.

---

*Documentation destinée à GitHub. Les exemples de secrets et d'identifiants sont des valeurs de remplacement, jamais des identifiants de production.*
