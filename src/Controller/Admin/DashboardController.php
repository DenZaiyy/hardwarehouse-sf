<?php

namespace App\Controller\Admin;

use App\Service\Admin\SalesDashboard;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminDashboard;
use EasyCorp\Bundle\EasyAdminBundle\Config\Dashboard;
use EasyCorp\Bundle\EasyAdminBundle\Config\MenuItem;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractDashboardController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AdminDashboard(routePath: '/{_locale}/admin', routeName: 'admin')]
#[IsGranted('ROLE_ADMIN', message: 'Vous n\'avez pas accès à cette section.')]
class DashboardController extends AbstractDashboardController
{
    public function __construct(
        private readonly SalesDashboard $salesDashboard,
        #[Autowire('%env(API_BASE_URL)%')]
        private readonly string $apiBaseUrl,
    ) {
    }

    #[\Override]
    public function index(): Response
    {
        return $this->render('admin/dashboard.html.twig', [
            'overview' => $this->salesDashboard->overview(),
            'period_days' => SalesDashboard::PERIOD_DAYS,
        ]);
    }

    #[\Override]
    public function configureDashboard(): Dashboard
    {
        return Dashboard::new()
            ->setTitle('HardWareHouse')
            ->setTranslationDomain('admin')
            ->setLocales(['fr', 'en'])
            ->renderContentMaximized()
        ;
    }

    #[\Override]
    public function configureMenuItems(): iterable
    {
        return [
            MenuItem::linkToDashboard('menu.dashboard', 'fa fa-home'),

            MenuItem::subMenu('menu.sales', 'fa-solid fa-cash-register')->setSubItems([
                MenuItem::linkTo(OrderCrudController::class, 'menu.orders', 'fa-solid fa-cart-shopping'),
                MenuItem::linkTo(InvoiceCrudController::class, 'menu.invoices', 'fa-solid fa-file-invoice'),
                MenuItem::linkTo(CreditNoteCrudController::class, 'menu.credit_notes', 'fa-solid fa-file-invoice-dollar'),
                MenuItem::linkTo(ShipmentCrudController::class, 'menu.shipments', 'fa-solid fa-box'),
            ]),

            MenuItem::subMenu('menu.customers', 'fa-solid fa-users')->setSubItems([
                // Même règle que UserCrudController : un simple administrateur recevrait un refus
                MenuItem::linkTo(UserCrudController::class, 'menu.users', 'fa-solid fa-users')->setPermission('ROLE_SUPER_ADMIN'),
                MenuItem::linkTo(AddressCrudController::class, 'menu.addresses', 'fa-solid fa-address-book'),
                MenuItem::linkTo(CartCrudController::class, 'menu.carts', 'fa-solid fa-basket-shopping'),
            ]),

            MenuItem::subMenu('menu.catalogue', 'fa-solid fa-microchip')->setSubItems([
                MenuItem::linkTo(RatingCrudController::class, 'menu.reviews', 'fa-solid fa-star'),
                MenuItem::linkTo(CarrierCrudController::class, 'menu.carriers', 'fa-solid fa-truck'),
                // Produits, stocks et promotions se gèrent dans le back-office de l'API, qui les sert à la boutique
                MenuItem::linkToUrl('menu.catalogue_back_office', 'fa-solid fa-arrow-up-right-from-square', $this->catalogueBackOfficeUrl())->setLinkTarget('_blank'),
            ]),

            MenuItem::linkToUrl('menu.back_to_site', 'fa-solid fa-rotate-left', '/')->setLinkTarget('_blank'),
            MenuItem::linkToLogout('menu.logout', 'fa-solid fa-arrow-right-from-bracket'),
        ];
    }

    /** Back-office de l'API, à l'origine d'API_BASE_URL : https://api.hardwarehouse.fr/admin en production */
    private function catalogueBackOfficeUrl(): string
    {
        $parts = parse_url($this->apiBaseUrl);
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return \sprintf('%s://%s%s/admin', $parts['scheme'] ?? 'https', $parts['host'] ?? '', $port);
    }
}
