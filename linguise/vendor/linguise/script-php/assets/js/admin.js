import $ from 'jquery';

import '../css/admin-main.scss';
import 'material-design-icons/iconfont/material-icons.css';

import CodeMirror from 'codemirror/lib/codemirror.js';
import 'codemirror/addon/hint/show-hint.js';
import 'codemirror/addon/hint/show-hint.css';
import 'codemirror/addon/hint/css-hint.js';
import 'codemirror/lib/codemirror.css';

import tippy from 'tippy.js';
import 'tippy.js/dist/tippy.css';

import './vendor/chosen.jquery.js';
import '../css/vendor/chosen.scss';
import './vendor/jquery-chosen-sortable.min.js';
import registerIframe from './register-iframe';
import formValidator from './form-validator';

import checkerBadgeUrl from '../images/transparent-checker.png';

import { LinguiseSwitcher } from 'script-js';

const sourceScript = document.currentScript;
const scriptUrl = new URL(sourceScript.src);
const checkerImageLocation = new URL(checkerBadgeUrl, scriptUrl);

/**
 * Hide the notification after a delay
 * @param {HTMLElement} [elm] the element to hide
 */
function linguiseDelayHideNotification(elm) {
    if (elm) {
        setTimeout(function () {
            elm.fadeOut(2000);
            setTimeout(() => {
                elm.remove();
            }, 2100);
        }, 3000);
    } else {
        const $elements = $('.linguise-notification-popup');
        if ($elements.length) {
            setTimeout(() => {
                $elements.fadeOut(2000);
                setTimeout(() => {
                    $elements.remove();
                }, 2100);
            }, 3000);
        }
    }
}

jQuery(document).ready(($) => {
    const globalState = {
        isSaving: false,
        isNoAPIKey: true,
        storedToken: null,
        activeTab: null,
        /** @type {string[]} */
        tabs: [],
        /** @type {string[]} */
        tabsHideSave: [],
        /** @type {HTMLInputElement[]} */
        coloramaSupported: [],
    };

    if (!window.linguise_configs) {
        // No linguise configs found, return early
        console.warn('No linguise configs found, exiting early.');
        return;
    }

    const globalConfig = window.linguise_configs.vars.configs;
    globalConfig.current_language = globalConfig.default_language;


    const customCssEditor = document.querySelector('[name="linguise_options[custom_css]"]');
    // Codemirror
    let cssEditor;
    if (customCssEditor) {
        cssEditor = CodeMirror.fromTextArea(customCssEditor, {
            theme: 'linguise-day',
            lineNumbers: true,
            lineWrapping : true,
            autoRefresh: true,
            styleActiveLine: true,
            fixedGutter: true,
            coverGutterNextToScrollbar: false,
            gutters: ['CodeMirror-lint-markers'],
            extraKeys: {"Ctrl-Space": "autocomplete"},
            mode: 'css',
        });
    }

    function updateConfigDemoScript(newConfig) {
        const previewContent = document.getElementById('dashboard-live-preview');
        previewContent.innerHTML = '';
        newConfig.demo_mode = true;
    
        const existingScript = document.querySelector('script#config-script');
        existingScript.textContent = `var linguise_configs = {vars: {configs: ${JSON.stringify(newConfig)}}}`;

        const instance = new LinguiseSwitcher();
        instance.initialize();
    }

    // Inject custom CSS
    const styleSheet = document.createElement('style');
    styleSheet.setAttribute('data-linguise-custom-css', '1');
    document.head.appendChild(styleSheet);
    if (globalConfig.custom_css) {
        styleSheet.innerHTML = globalConfig.custom_css;
    }
    cssEditor && cssEditor.on('blur', (instance, ev) => {
        const value = instance.getValue();
        if (customCssEditor) {
            customCssEditor.value = value;
        }
        globalConfig.custom_css = value;
        styleSheet.innerHTML = value;
    });

    // Get all the tabs
    const tabs = $('.nav-tabs[data-toggle="tab"]');
    const $saveButton = $('.save-settings-btn');
    tabs.each((_, tab) => {
        const { target, saveHide } = tab.dataset;
        globalState.tabs.push(target);
        if (tab.classList.contains('active') && !globalState.activeTab) {
            globalState.activeTab = target;
            const $target = document.querySelector(`#${target}`);
            if ($target) {
                $target.classList.add('active');
                $target.setAttribute('data-linguise-fieldset', target);
            }
        } else if (tab.classList.contains('active') && globalState.activeTab && globalState.activeTab !== target) {
            // Remove active class from other tabs
            tab.classList.remove('active');
            const $target = document.querySelector(`#${target}`);
            if ($target) {
                $target.classList.remove('active');
                $target.setAttribute('data-linguise-fieldset', target);
            }
        }

        if (saveHide && saveHide === '1') {
            globalState.tabsHideSave.push(target);
        }
    });

    function toggleTab(targetTab) {
        // Toggle tabs
        tabs.each((index, tab) => {
            const tabTarget = $(tab).data('target');
            const $target = document.querySelector(`[data-id="${tabTarget}"]`);
            if (targetTab === tabTarget) {
                tab.classList.add('active');
                $target?.classList.add('active');
                globalState.activeTab = targetTab;
            } else {
                tab.classList.remove('active');
                $target?.classList.remove('active');
            }

            if (globalState.tabsHideSave.includes(targetTab)) {
                $saveButton.hide();
            } else {
                $saveButton.show();
            }
        });
    }

    // Listen for hash change
    window.addEventListener('hashchange', (ev) => {
        const hash = window.location.hash.replace('#', '');
        // Check if hash exists in the tabs
        const tab = globalState.tabs.find((tab) => tab === hash);
        if (tab && tab !== globalState.activeTab) {
            // Toggle the tab
            toggleTab(tab);
            if (tab === 'advanced') {
                setTimeout(() => {
                    // we refresh editor
                    cssEditor?.refresh();
                }, 1);
            }
        }
    });

    tabs.on('click', (ev) => {
        ev.stopPropagation();
        ev.preventDefault();

        // Get dataset
        const { target } = ev.currentTarget.dataset;

        // Modify hash instead
        window.location.hash = target;
    });

    // Onload, check current hash
    const hash = window.location.hash.replace('#', '');
    if (hash && globalState.tabs.includes(hash)) {
        // Toggle the tab
        toggleTab(hash);
        if (hash === 'advanced') {
            setTimeout(() => {
                // we refresh editor
                cssEditor?.refresh();
            }, 1);
        }
    }

    const hasToken = Boolean(globalConfig.token?.trim());
    if (!hasToken) {
        // Check if we have set a hash, if not we ignore it.
        if (hash) {
            // If we have hash, we change it to the first tab
            window.location.hash = globalState.tabs[0];
        }
    }

    $('.chat-with-us').on('click', (ev) => {
        window.Tawk_API.toggle();
    });

    $('.chosen-select').chosen().chosenSortable();

    /**
     * Get language name from the code
     * @param {string} code the language code
     * @returns {string}
     */
    function getLanguageName(code) {
        const name = globalConfig.all_languages[code]?.name;
        const originalName = globalConfig.all_languages[code]?.original_name;
        const displayedName = globalConfig.language_name_display === 'en' ? name : originalName;
        return displayedName || code;
    }

    const languageCodeRegex = /\(([\w-]{2,5})\)$/;

    $('#ms-translate-into').on('chosen_sortabled', (ev) => {
        const languages = {};
        const sortedLists = [];
        languages[globalConfig.current_language] = getLanguageName(globalConfig.current_language);

        $('#ms_translate_into_chosen .search-choice').each((_, elem) => {
            const code = $(elem).data('code');
            languages[code] = getLanguageName(code);
            sortedLists.push(code);
        });

        globalConfig.enabled_languages = sortedLists;
        globalConfig.language_flag_order = sortedLists;
        globalConfig.languages = languages;
        $('[name="enabled_languages_sortable"]').val(sortedLists.join()).trigger('change');
        updateConfigDemoScript(globalConfig);
    });

    function rerenderLanguagesList() {
        const original = document.querySelector('select[name="linguise_options[default_language]"]');
        globalConfig.default_language = original.value;
        globalConfig.current_language = original.value;

        const languages = {};
        languages[globalConfig.current_language] = getLanguageName(globalConfig.current_language);
        /** @type {string[]} */
        const enabledLanguages = [];
        const translateInto = document.querySelector('#ms-translate-into');
        const selectedLanguages = translateInto.querySelectorAll('option');
        selectedLanguages.forEach((option) => {
            if (!option.selected) {
                return;
            }
            if (option.value === globalConfig.current_language) {
                option.setAttribute('disabled', 'disabled');
            } else {
                option.removeAttribute('disabled');
            }
            enabledLanguages.push(option.value);
        });

        globalConfig.enabled_languages = enabledLanguages.filter((lang) => lang !== globalConfig.current_language);
        // remove languages that is default language
        selectedLanguages.forEach((option) => {
            if (option.value === globalConfig.current_language && option.selected) {
                option.selected = false;
                // trigger for removal
                $(translateInto).trigger('chosen:updated');
            }
        });

        enabledLanguages.forEach((lang) => {
            languages[lang] = getLanguageName(lang);
        });
        globalConfig.languages = languages;
    }

    $('select[name="linguise_options[default_language]"]').on('change', (ev) => {
        rerenderLanguagesList();
        updateConfigDemoScript(globalConfig);
    });
    $('#ms-translate-into').on('change', (ev) => {
        rerenderLanguagesList();
        updateConfigDemoScript(globalConfig);
    });

    /**
     * A list of radio inputs that need to be rerendered
     * @type {string[]}
     */
    const radioInputRerenderLanguages = [
        'language_name_display',
    ];

    // Radio buttons
    $("[data-linguise-radio]").on('change', (ev) => {
        const targetName = ev.currentTarget.dataset.linguiseRadio;
        if (targetName) {
            globalConfig[targetName] = ev.currentTarget.value;
            if (targetName === 'flag_display_type' && ev.originalEvent && ev.originalEvent.isTrusted) {
                const customizedMarker = document.querySelector('[data-flag-display-type-customized]');
                if (customizedMarker) {
                    customizedMarker.value = '1';
                }
            }
            if (radioInputRerenderLanguages.includes(targetName)) {
                rerenderLanguagesList();
            }
            updateConfigDemoScript(globalConfig);
        }

        // Check if it has data-target-hideable
        const targetHideable = ev.currentTarget.dataset.targetHideable;
        const targetHideIs = ev.currentTarget.dataset.hideableIs;
        if (targetHideable && targetHideIs) {
            const $target = $(`[data-hideable="${targetHideable}"]`);
            const targetHideValues = targetHideIs.split(',').map((value) => value.trim());
            if (targetHideValues.includes(ev.currentTarget.value)) {
                $target.show();
            } else {
                $target.hide();
            }
        }
    });
    $('[data-linguise-radio="flag_display_type"]').on('click', (ev) => {
        if (ev.originalEvent && ev.originalEvent.isTrusted) {
            const customizedMarker = document.querySelector('[data-flag-display-type-customized]');
            if (customizedMarker) {
                customizedMarker.value = '1';
            }
        }
    });
    // Radio buttons with number casting
    $("[data-linguise-radio-int]").on('change', (ev) => {
        const targetName = ev.currentTarget.dataset.linguiseRadioInt;
        const correctValue = ev.currentTarget.dataset.linguiseRadioIntCorrect;
        if (targetName && correctValue) {
            globalConfig[targetName] = ev.currentTarget.value === correctValue ? 1 : 0;
            updateConfigDemoScript(globalConfig);
        }
    });
    // Input checkbox with number
    $("[data-int-checkbox]").on('change', (ev) => {
        const targetName = ev.currentTarget.dataset.intCheckbox;
        let checked = ev.currentTarget.checked;
        if (!checked && (targetName === 'enable_flag' || targetName === 'enable_language_name')) {
            const otherTargetName = targetName === 'enable_flag' ? 'enable_language_name' : 'enable_flag';
            const otherTarget = document.querySelector(`[data-int-checkbox="${otherTargetName}"]`);
            if (otherTarget && !otherTarget.checked) {
                ev.currentTarget.checked = true;
                checked = true;
            }
        }
        if (targetName) {
            globalConfig[targetName] = checked ? 1 : 0;
            updateConfigDemoScript(globalConfig);
        }
    });
    // Numbers input
    $("[data-linguise-int]").on('change', (ev) => {
        const targetName = ev.currentTarget.dataset.linguiseInt;
        if (targetName) {
            const number = parseInt(ev.currentTarget.value, 10);
            if (!Number.isNaN(number)) {
                globalConfig[targetName] = number;
                updateConfigDemoScript(globalConfig);
            }
        }
    });

    // Pre/post-text inputs
    $("[data-linguise-text]").on('change', (ev) => {
        const targetName = ev.currentTarget.dataset.linguiseText;
        if (targetName) {
            globalConfig[targetName] = ev.currentTarget.value;
            updateConfigDemoScript(globalConfig);
        }
    });

    /**
     * Parse hex color string into RGB object
     * 
     * @param {string} hex hex color string
     * @returns {object} RGB object
     */
    function parseHexColor(hex) {
        // Remove the hash symbol if present
        hex = hex.replace('#', '');
        // Check if this shorthand
        if (hex.length === 3) {
            hex = hex.split('').map((char) => char + char).join('');
        } else if (hex.length !== 6) {
            return null;
        }

        hex = hex.toUpperCase();

        // Check if this is a valid hex color
        if (!/^[0-9A-F]{6}$/i.test(hex)) {
            return null;
        }

        const r = parseInt(hex.slice(0, 2), 16);
        const g = parseInt(hex.slice(2, 4), 16);
        const b = parseInt(hex.slice(4, 6), 16);

        return { r, g, b };
    }

    /**
     * Clamp a color component between 0 and 255
     * @param {number|string} component the component value
     * @returns {number} the clamped component
     */
    function clampComponent(component) {
        return Math.min(255, Math.max(0, Math.round(Number(component) || 0)));
    }

    /**
     * Clamp an alpha value between 0 and 1
     * @param {number|string} alpha the alpha value
     * @returns {number} the clamped alpha
     */
    function clampAlpha(alpha) {
        const parsed = Number(alpha);
        if (!Number.isFinite(parsed)) {
            return 1;
        }
        return Math.min(1, Math.max(0, parsed));
    }

    /**
     * Parse a CSS color (HEX, RGB, or RGBA) into its RGBA components
     * @param {string} value the CSS color
     * @returns {{r: number, g: number, b: number, a: number} | null} the parsed color or null
     */
    function parseRgbaColor(value) {
        if (typeof value !== 'string') {
            return null;
        }

        const color = value.trim().toLowerCase();
        const rgbaMatch = color.match(/^rgba?\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})\s*(?:,\s*([\d.]+)\s*)?\)$/);

        if (rgbaMatch) {
            return {
                r: clampComponent(rgbaMatch[1]),
                g: clampComponent(rgbaMatch[2]),
                b: clampComponent(rgbaMatch[3]),
                a: rgbaMatch[4] === undefined ? 1 : clampAlpha(rgbaMatch[4]),
            };
        }

        const rgb = parseHexColor(color);
        if (rgb) {
            return { ...rgb, a: 1 };
        }

        return null;
    }

    /**
     * Combine RGBA components into a single rgba() color string
     * @param {{r: number, g: number, b: number, a: number}} color the color components
     * @returns {string} rgba color string
     */
    function toRgbaColor({ r, g, b, a }) {
        return `rgba(${clampComponent(r)}, ${clampComponent(g)}, ${clampComponent(b)}, ${Math.round(clampAlpha(a) * 100) / 100})`;
    }

    /**
     * Combine color and alpha transparency
     * @param {string} color hex, rgb, or rgba color string
     * @param {number} alpha float number from 0 to 1
     * @returns {string | null} rgba color string
     */
    function mixinColorAndAlpha(color, alpha) {
        const rgba = parseRgbaColor(color);
        if (!rgba) {
            return null;
        }

        return toRgbaColor({ ...rgba, a: alpha });
    }

    function setAlpharamaInput(targetElement, hexColor, alphaValue) {
        // Combine both values into a single CSS variable
        const mixedIn = mixinColorAndAlpha(hexColor, alphaValue);

        if (mixedIn !== null) {
            // Set the background to the new value
            targetElement.style.backgroundImage = `linear-gradient(${mixedIn}), url(${checkerImageLocation.href})`;
        }
        return mixedIn;
    }

    // colorama
    $('[data-colorama]').each((_, elem) => {
        const $elem = $(elem);
        // Find alpharama pair
        const parent = elem.parentElement;
        const alpharamaInput = parent.querySelector('[data-alpharama]');
        const alpharamaBadge = parent.querySelector('[data-alpharama-target]');
        // Iris normalizes the input value to HEX on init, which drops the alpha channel
        const initialColor = parseRgbaColor(elem.value);

        if (alpharamaInput && alpharamaBadge) {
            setAlpharamaInput(alpharamaBadge, elem.value, alpharamaInput.value);
        }

        $elem.iris({
            hide: true,
            change: function (event, ui) {
                const targetName = $(this).data('colorama');
                const target = $(`[data-colorama-target="${targetName}"]`);
                const hexColor = ui.color.toString();
                target.css('background-color', hexColor);
                globalConfig[targetName] = hexColor;
                if (alpharamaInput && alpharamaBadge) {
                    const withAlpha = setAlpharamaInput(alpharamaBadge, hexColor, alpharamaInput.value);
                    if (withAlpha) {
                        globalConfig[targetName] = withAlpha;
                    }
                }
                if (elem.dataset.coloramaRgba !== undefined) {
                    // Single-value RGBA option: keep the alpha channel in the stored value.
                    // Iris writes the HEX value back to the input after this callback, so
                    // re-apply the RGBA value on the next tick.
                    const applyRgba = () => {
                        const alpha = alpharamaInput ? clampAlpha(alpharamaInput.value) : 1;
                        const rgba = toRgbaColor({ ...(parseRgbaColor(hexColor) || { r: 0, g: 0, b: 0, a: 1 }), a: alpha });
                        elem.value = rgba;
                        globalConfig[targetName] = rgba;
                    };
                    applyRgba();
                    setTimeout(applyRgba, 0);
                }
                // Dispatch event to trigger validation changes
                this.dispatchEvent(new Event('input', { bubbles: true }));
                updateConfigDemoScript(globalConfig);
            }
        });
        globalState.coloramaSupported.push(elem);

        // Restore the alpha channel iris dropped while normalizing the value
        if (elem.dataset.coloramaRgba !== undefined && initialColor && initialColor.a < 1) {
            const alpha = alpharamaInput ? clampAlpha(alpharamaInput.value) : initialColor.a;
            const rgba = toRgbaColor({ ...(parseRgbaColor(elem.value) || initialColor), a: alpha });
            elem.value = rgba;
            globalConfig[elem.dataset.colorama] = rgba;
        }

        const picker = parent.querySelector('.iris-picker');

        elem.addEventListener('focus', (ev) => {
            picker.style.display = 'block';
        });
    });

    // alpharama
    $('[data-alpharama]').each((_, elem) => {
        const target = elem.dataset.alpharama;
        const targetElem = document.querySelector(`[data-alpharama-target="${target}"]`);

        // Find colorama pair
        const parent = elem.parentElement;
        const coloramaInput = parent.querySelector('[data-colorama]');

        elem.addEventListener('change', (ev) => {
            const value = parseFloat(ev.currentTarget.value) ?? 1.0;
            const hexValue = coloramaInput.value;

            const withAlpha = setAlpharamaInput(targetElem, hexValue, value);
            globalConfig[target] = value;
            if (withAlpha) {
                globalConfig[target.replace('_alpha', '')] = withAlpha;
            }

            if (coloramaInput.dataset.coloramaRgba !== undefined) {
                // Single-value RGBA option: store the combined color in the color input
                const rgba = toRgbaColor({ ...(parseRgbaColor(hexValue) || { r: 0, g: 0, b: 0, a: 1 }), a: value });
                coloramaInput.value = rgba;
                globalConfig[coloramaInput.dataset.colorama] = rgba;
                coloramaInput.dispatchEvent(new Event('input', { bubbles: true }));
            }

            updateConfigDemoScript(globalConfig);
        })
    });

    // After it done, we check if outside the colorama is clicked
    document.addEventListener('click', (ev) => {
        if (ev.target.closest('.linguise-color-group') === null) {
            // Close all colorama pickers
            globalState.coloramaSupported.forEach((elem) => {
                const parent = elem.parentElement;
                const picker = parent.querySelector('.iris-picker');
                // check what display mode is it
                const displayMode = picker.style.display;
                if (displayMode === 'none') {
                    return;
                }
                picker.style.display = 'none';
            });
        }
    });

    $('[data-colorama-target]').on('click', (ev) => {
        // stop propagation
        ev.stopPropagation();
        ev.preventDefault();

        // Get parent element
        const parent = ev.currentTarget.parentElement;
        const picker = parent.querySelector('.iris-picker');
        const displayMode = picker.style.display;
        // show
        if (displayMode === 'none') {
            picker.style.display = 'block';
        } else {
            picker.style.display = 'none';
        }
    });

    const copyToClipboard = (text) => {
        if (window.navigator.clipboard) {
            window.navigator.clipboard.writeText(text)
                .then(() => {
                    const elemMade = $('<div class="linguise-notification-popup"><span class="material-icons">done</span>Copied to clipboard</div>');
                    $('body').append(elemMade);
                    linguiseDelayHideNotification(elemMade);
                })
                .catch(err => {
                    console.log(err);
                    const elemMade = $('<div class="linguise-notification-popup"><span class="material-icons fail">close</span>Failed copying to clipboard</div>');
                    $('body').append(elemMade);
                    linguiseDelayHideNotification(elemMade);
                });
        } else {
            const elemMade = $('<div class="linguise-notification-popup"><span class="material-icons fail">close</span>Failed copying to clipboard</div>');
            $('body').append(elemMade);
            linguiseDelayHideNotification(elemMade);
        }
    }

    // copy to clipboard thing for each element
    const clipboardStuff = document.querySelectorAll('[data-clipboard-text]');
    clipboardStuff.forEach((elem) => {
        elem.addEventListener('click', (ev) => {
            ev.preventDefault();
            const clipText = ev.currentTarget?.getAttribute('data-clipboard-text');
            if (clipText) {
                copyToClipboard(clipText);
            }
        })
    });

    // Cache checkbox, on input value change
    $('[name="linguise_options[cache_enabled]"]').on('change', (ev) => {
        if (ev.currentTarget.checked) {
            $('[data-id="cache-wrapper"]').show();
        } else {
            $('[data-id="cache-wrapper"]').hide();
        }
    });
    $('[name="linguise_options[cache_enabled]"]').trigger('change');

    // Cache ignore parameters checkbox, on input value change
    $('[name="linguise_options[cache_ignore_parameters]"]').on('change', (ev) => {
        if (ev.currentTarget.checked) {
            $('[data-id="cache-ignore-params-wrapper"]').show();
        } else {
            $('[data-id="cache-ignore-params-wrapper"]').hide();
        }
    });
    $('[name="linguise_options[cache_ignore_parameters]"]').trigger('change');

    // Cache skip content hash checkbox, on input value change
    $('[name="linguise_options[cache_skip_content_hash]"]').on('change', (ev) => {
        if (ev.currentTarget.checked) {
            $('[data-id="cache-skip-content-hash-wrapper"]').show();
        } else {
            $('[data-id="cache-skip-content-hash-wrapper"]').hide();
        }
    });
    $('[name="linguise_options[cache_skip_content_hash]"]').trigger('change');

    // Clear cache
    $('[data-linguise-action="clear-cache"]').on('click', (ev) => {
        ev.preventDefault();
        const href = ev.currentTarget.getAttribute('data-action-link');
        $.ajax({
            url: href,
            method: 'POST',
            success: (data) => {
                if (typeof data === 'string') {
                    if (data === '0' || data === '') {
                        data = 'Cache empty!';
                    }
                    const elemMade = $('<div class="linguise-notification-popup"><span class="material-icons">done</span> ' + data + '</div>');
                    $('body').append(elemMade);
                    linguiseDelayHideNotification(elemMade);
                } else {
                    const elemMade = $('<div class="linguise-notification-popup"><span class="material-icons fail">close</span> Failed to clear cache!</div>');
                    $('body').append(elemMade);
                    linguiseDelayHideNotification(elemMade);
                }
            },
            error: (xhr, status, error) => {
                // Handle the error response here
                console.error('Error:', error);
                const responseData = xhr.responseJSON;
                let baseElement = '<div class="linguise-notification-popup"><span class="material-icons fail">close</span> ';
                if (responseData && responseData.message) {
                    baseElement += responseData.message;
                } else {
                    baseElement += 'Failed to clear cache!';
                }
                baseElement += '</div>';
                const elemMade = $(baseElement);
                $('body').append(elemMade);
                linguiseDelayHideNotification(elemMade);
            },
        });
    });
    // Clear debug file
    $('[data-linguise-action="clear-debug"]').on('click', (ev) => {
        ev.preventDefault();
        const href = ev.currentTarget.getAttribute('href');
        $.ajax({
            url: href,
            method: 'POST',
            success: (data) => {
                if (!data.error) {
                    const elemMade = $('<div class="linguise-notification-popup"><span class="material-icons">done</span> ' + data.message + '</div>');
                    $('body').append(elemMade);
                    linguiseDelayHideNotification(elemMade);
                } else {
                    console.error('Clear debug:', data.message);
                    const elemMade = $('<div class="linguise-notification-popup"><span class="material-icons fail">close</span> Failed to clear debug file!</div>');
                    $('body').append(elemMade);
                    linguiseDelayHideNotification(elemMade);
                }
            },
            error: (xhr, status, error) => {
                // Handle the error response here
                console.error('Error:', error);
                const responseData = xhr.responseJSON;
                let baseElement = '<div class="linguise-notification-popup"><span class="material-icons fail">close</span> ';
                if (responseData && responseData.message) {
                    baseElement += responseData.message;
                } else {
                    baseElement += 'Failed to clear debug file!';
                }
                baseElement += '</div>';
                const elemMade = $(baseElement);
                $('body').append(elemMade);
                linguiseDelayHideNotification(elemMade);
            },
        });
    });

    // Add shortcut to window to enable linguise options
    window.forceEnableLinguise = () => {
        // find all linguise-options
        const linguiseOptions = document.querySelectorAll('.linguise-options');
        linguiseOptions.forEach((elem) => {
            elem.classList.remove('is-disabled');
        });
    }

    // Add stuff to languages
    globalConfig.enabled_languages.forEach((lang) => {
        // Get the language name from all_languages
        const langName = globalConfig.all_languages[lang]?.name || lang;
        globalConfig.languages[lang] = langName;
    });

    // Do the color mixing for the alpharama inputs for now
    const flagShadowColor = globalConfig.flag_shadow_color || '#000000';
    const flagShadowAlpha = globalConfig.flag_shadow_color_alpha || 1.0;
    const mixedFlagShadow = mixinColorAndAlpha(flagShadowColor, flagShadowAlpha);
    if (mixedFlagShadow) {
        globalConfig.flag_shadow_color = mixedFlagShadow;
    }
    const flagHoverColor = globalConfig.flag_hover_shadow_color || '#000000';
    const flagHoverAlpha = globalConfig.flag_hover_shadow_color_alpha || 1.0;
    const mixedFlagHover = mixinColorAndAlpha(flagHoverColor, flagHoverAlpha);
    if (mixedFlagHover) {
        globalConfig.flag_hover_shadow_color = mixedFlagHover;
    }

    // Intercept form submit
    formValidator(document.querySelector('form.linguise-config-form'));

    // Render switcher preview
    updateConfigDemoScript(globalConfig);

    document.querySelectorAll('template[data-linguise="modal-iframe"]').forEach((template) => {
        /** @type {HTMLDivElement} */
        const rootFrame = template.content.querySelector('.linguise-modal-warn-area').cloneNode(true);
        const templateName = template.getAttribute('data-template');
        rootFrame.setAttribute('data-linguise-popup', templateName);

        // check if we already attached it
        if (!document.querySelector(`[data-linguise-popup="${templateName}"]`)) {
            document.body.appendChild(rootFrame);
        }
    });

    // Install the preview toggler
    const previewVisible = 'preview-visible';
    const previewToggle = document.querySelector('.preview-toggle');
    const previewArea = document.querySelector('.preview-area');
    previewToggle.addEventListener('click', (ev) => {
        ev.preventDefault();

        previewToggle.classList.toggle(previewVisible);
        previewArea.classList.toggle(previewVisible);
    });

    // Logout button
    document.querySelectorAll('[data-linguise-action="logout"]').forEach((logoutBtn) => {
        logoutBtn.addEventListener('click', (ev) => {
            ev.preventDefault();

            const href = new URL(logoutBtn.getAttribute('data-href'));
            href.searchParams.set('linguise_action', 'logout');

            $.ajax({
                url: href,
                method: 'POST',
                success: (data) => {
                    if (!data.error) {
                        // Redirect to the logout URL
                        window.location.reload();
                    } else {
                        const elemMade = $('<div class="linguise-notification-popup"><span class="material-icons fail">close</span> Failed to logout!</div>');
                        $('body').append(elemMade);
                        linguiseDelayHideNotification(elemMade);
                    }
                },
                error: (err) => {
                    const elemMade = $('<div class="linguise-notification-popup"><span class="material-icons fail">close</span> Failed to logout!</div>');
                    $('body').append(elemMade);
                    linguiseDelayHideNotification(elemMade);
                }
            })
        });
    });

    registerIframe();
});

jQuery(document).ready(($) => {
    // Separete load for hide notification
    linguiseDelayHideNotification();

    // Reset history state
    window.history.replaceState(null, null, window.location.href);

    const tippies = document.querySelectorAll('[data-tippy]');
    tippies.forEach((tippyElem) => {
        const placement = tippyElem.dataset.tippyDirection || 'top';
        tippy(tippyElem, {
            theme: 'reviews',
            animation: 'scale',
            animateFill: false,
            maxWidth: 300,
            duration: 0,
            arrow: true,
            placement,
            onShow(instance) {
                instance.setContent(instance.reference.dataset.tippy);
                instance.popper.hidden = instance.reference.dataset.tippy ? false : true;
                const tippyBox = instance.popper.querySelector('.tippy-box');
                if (tippyBox) {
                    tippyBox.classList.add('show');
                }
            },
        });
    });    
});
