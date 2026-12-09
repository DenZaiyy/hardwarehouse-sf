import './stimulus_bootstrap.js';
// Polices servies par la boutique (Fontsource, licence OFL) : plus aucune requête vers Google Fonts
import '@fontsource-variable/montserrat/index.css';
import '@fontsource-variable/montserrat/wght-italic.css';
import '@fontsource-variable/exo-2/index.css';
import '@fontsource-variable/exo-2/wght-italic.css';
// Bandeau de consentement servi par la boutique (CookieConsent v3, licence MIT)
import 'vanilla-cookieconsent/dist/cookieconsent.css';
import './styles/app.css';
import './consent.js';

const button = document.getElementById('goTop');

if (button) {
    window.addEventListener('scroll', () => {
        if (window.scrollY > 100) {
            button.classList.remove('opacity-0', 'invisible', 'translate-y-4');
            button.classList.add('opacity-100', 'visible', 'translate-y-0');
        } else {
            button.classList.add('opacity-0', 'invisible', 'translate-y-4');
            button.classList.remove('opacity-100', 'visible', 'translate-y-0');
        }
    });

    button.addEventListener('click', () => {
        window.scrollTo({
            top: 0,
            behavior: 'smooth'
        });
    });
}
