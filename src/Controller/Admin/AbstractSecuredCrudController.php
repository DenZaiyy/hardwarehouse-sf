<?php

namespace App\Controller\Admin;

use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;

/**
 * Classe de base des contrôleurs CRUD de l'administration.
 *
 * Chaque contrôleur qui en hérite porte lui-même son #[IsGranted] : les attributs PHP ne s'héritent pas, et Symfony ne lit
 * que ceux de la classe concrète, si bien qu'un attribut posé ici ne protégeait aucun écran (B109). AdminControllersRoleTest
 * fait échouer la CI quand un contrôleur l'oublie. C'est la protection colocalisée avec le code, indépendante de la règle
 * access_control de security.yaml, qui avait cessé de correspondre aux routes quand elles ont pris le préfixe de la langue.
 *
 * @template TEntity of object
 *
 * @extends AbstractCrudController<TEntity>
 */
abstract class AbstractSecuredCrudController extends AbstractCrudController
{
}
