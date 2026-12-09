import * as CookieConsent from 'vanilla-cookieconsent';

// Bandeau de consentement servi par la boutique (B35). Le mode consentement de Google est déjà refusé par défaut
// (_partials/_consent.html.twig) : ce module le met à jour et ne charge Tag Manager qu'après l'accord pour la
// mesure d'audience, une seule fois par page.
const element = document.getElementById('consent-config');

function loadTagManager(id) {
    if (!id || window.hwhTagManagerLoaded) {
        return;
    }
    window.hwhTagManagerLoaded = true;
    window.dataLayer = window.dataLayer || [];
    window.dataLayer.push({'gtm.start': new Date().getTime(), event: 'gtm.js'});
    const script = document.createElement('script');
    script.async = true;
    script.src = `https://www.googletagmanager.com/gtm.js?id=${encodeURIComponent(id)}`;
    document.head.append(script);
}

if (element) {
    const {locale, gtmId, translation} = JSON.parse(element.textContent);

    const apply = () => {
        const granted = CookieConsent.acceptedCategory('analytics');
        window.gtag('consent', 'update', {analytics_storage: granted ? 'granted' : 'denied'});
        if (granted) {
            loadTagManager(gtmId);
        }
    };

    // Turbo remplace le <body> à chaque visite, et avec lui le bandeau que la bibliothèque y a ajouté
    document.addEventListener('turbo:before-render', (event) => {
        const banner = document.getElementById('cc-main');
        if (banner) {
            event.detail.newBody.append(banner);
        }
    });

    // Le lien « Gérer les cookies » est remplacé à chaque visite : l'écouteur reste sur le document
    document.addEventListener('click', (event) => {
        if (event.target.closest('[data-consent-preferences]')) {
            event.preventDefault();
            CookieConsent.showPreferences();
        }
    });

    CookieConsent.run({
        categories: {
            necessary: {enabled: true, readOnly: true},
            // Refus ou retrait : les cookies d'Analytics déjà déposés disparaissent. Après un retrait, la page se
            // recharge : Tag Manager, déjà chargé, enverrait sinon des mesures sans cookie jusqu'au prochain
            // rechargement complet, que la navigation Turbo ne fait jamais
            analytics: {autoClear: {cookies: [{name: /^_ga/}], reloadPage: true}},
        },
        language: {default: locale, translations: {[locale]: translation}},
        onConsent: apply,
        onChange: apply,
    });

    // Accord déjà donné (chargement complet d'une page, retour de Stripe) : la mise à jour du consentement et Tag Manager
    // passent tout de suite, avant les événements e-commerce des contrôleurs Stimulus. onConsent n'arrive qu'après une
    // attente interne de la bibliothèque, et Tag Manager aurait traité ces événements avec le consentement refusé.
    if (CookieConsent.validConsent()) {
        apply();
    }
}
