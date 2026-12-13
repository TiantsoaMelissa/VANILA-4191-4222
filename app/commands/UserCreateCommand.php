<?php

declare(strict_types=1);

namespace App\Command;

use App\Utils\Config;
use App\Utils\CurrentUser;
use App\Utils\DatabaseFactory;
use App\Utils\Env;
use flight\commands\AbstractBaseCommand;
use flight\database\SimplePdo;

/**
 * Crée un compte du personnel (table users).
 *
 * Usage : php runway user:create
 *
 * Le mot de passe est demandé en saisie masquée et n'est jamais écrit dans un
 * fichier de configuration (voir SECURITY.md) : seul son hachage est stocké.
 *
 * Nécessaire pour disposer d'un premier administrateur, seul rôle autorisé à
 * ouvrir /admin/journal et à changer les rôles.
 *
 * Note : vit sous app/commands/ (minuscules) pour la découverte Runway.
 */
class UserCreateCommand extends AbstractBaseCommand
{
    /**
     * @param array<string,mixed> $config From .runway-config.json
     */
    public function __construct(array $config)
    {
        parent::__construct('user:create', 'Create a staff user (users table)', $config);
    }

    public function execute(): void
    {
        $io = $this->io();
        $projectRoot = getcwd();

        if ($projectRoot === false) {
            $io->error('Unable to determine project root (getcwd failed).', true);
            return;
        }

        try {
            $appConfig = $this->loadAppConfig($projectRoot);
            $db = DatabaseFactory::create($appConfig);
        } catch (\Throwable $e) {
            $io->error($e->getMessage(), true);
            return;
        }

        $username = trim((string) $io->prompt('Identifiant'));
        $telephone = trim((string) $io->prompt('Téléphone'));

        if ($username === '' || $telephone === '') {
            $io->error('Identifiant et téléphone sont obligatoires.', true);
            return;
        }

        // choice() est masqué par un @method de la librairie CLI : on reste sur prompt()
        $roles = implode(', ', array_keys(CurrentUser::roleLabels()));
        $role = strtoupper(trim((string) $io->prompt(
            'Rôle (' . $roles . ')',
            CurrentUser::ROLE_ADMINISTRATEUR
        )));

        if (!CurrentUser::isKnownRole($role)) {
            $io->error('Rôle inconnu.', true);
            return;
        }

        $password = (string) $io->promptHidden('Mot de passe (8 caractères minimum)');

        if (strlen($password) < 8) {
            $io->error('Le mot de passe doit contenir au moins 8 caractères.', true);
            return;
        }

        if ($this->exists($db, $username, $telephone)) {
            $io->error('Cet identifiant ou ce téléphone existe déjà.', true);
            return;
        }

        try {
            $db->runQuery(
                'INSERT INTO users (username, telephone, password_hash, role) VALUES (?, ?, ?, ?)',
                [$username, $telephone, password_hash($password, PASSWORD_DEFAULT), $role]
            );
        } catch (\Throwable $e) {
            $io->error('Création impossible : ' . $e->getMessage(), true);
            return;
        }

        $io->ok("Utilisateur {$username} créé avec le rôle {$role}.", true);
    }

    private function exists(SimplePdo $db, string $username, string $telephone): bool
    {
        $row = $db->fetchRow(
            'SELECT id FROM users WHERE username = ? OR telephone = ?',
            [$username, $telephone]
        );

        return $row !== null;
    }

    private function loadAppConfig(string $projectRoot): Config
    {
        Env::load($projectRoot . DIRECTORY_SEPARATOR . '.env');

        $configFile = $projectRoot . DIRECTORY_SEPARATOR . 'app'
            . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'config.php';

        if (!is_file($configFile)) {
            throw new \RuntimeException(
                'app/config/config.php not found. Copy config_sample.php first.'
            );
        }

        $fileConfig = require $configFile;

        if (!is_array($fileConfig)) {
            throw new \RuntimeException('config.php must return an array.');
        }

        return new Config(Config::mergeEnv($fileConfig, $_ENV));
    }
}
