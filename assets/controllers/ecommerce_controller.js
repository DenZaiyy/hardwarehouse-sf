import { Controller } from '@hotwired/stimulus';
import * as CookieConsent from 'vanilla-cookieconsent';

/*
 * Événements e-commerce de GA4 préparés par le serveur (docs/2026-12-09-conception-suivi-ecommerce.md). Ils partent
 * quand l'élément apparaît (page, rendu Turbo, rendu d'un Live Component), seulement après l'accord pour la mesure
 * d'audience, et jamais pendant un aperçu de Turbo : le retour arrière enverrait sinon la même vue deux fois.
 */
export default class extends Controller {
    static values = {events: Array};

    connect() {
        if (document.documentElement.hasAttribute('data-turbo-preview') || !CookieConsent.acceptedCategory('analytics')) {
            return;
        }

        window.dataLayer = window.dataLayer || [];
        for (const {event, ecommerce} of this.eventsValue) {
            // Recommandation de Google : vider l'objet ecommerce de l'événement précédent
            window.dataLayer.push({ecommerce: null});
            window.dataLayer.push({event, ecommerce});
        }
    }
}
