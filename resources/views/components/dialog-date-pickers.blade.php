{{-- Shows the date picker inside the open <dialog>; a modal dialog covers everything outside itself, including the picker's default place. --}}
@pushOnce('scripts')
    <script type="module">
        const selector = 'dialog input[data-jdp]';

        const moveDatepickerInto = (modal) => {
            jalaliDatepicker.updateOptions({ persianDigits: true, selector, container: `#${modal.id}` });

            for (const elementName of ['jdp-container', 'jdp-overlay']) {
                const element = document.querySelector(elementName);
                if (elementName === 'jdp-overlay' && element) {
                    element.style.position = 'fixed';
                }

                if (element && element.parentElement !== modal) {
                    modal.appendChild(element);
                }
            }
        };

        const inputs = document.querySelectorAll(selector);
        if (inputs.length) {
            jalaliDatepicker.startWatch({ persianDigits: true, selector, container: `#${inputs[0].closest('dialog').id}` });
        }

        inputs.forEach((input) => {
            const modal = input.closest('dialog');

            input.addEventListener('pointerdown', (event) => {
                event.preventDefault();
                moveDatepickerInto(modal);
                input.focus({ preventScroll: true });
                jalaliDatepicker.show(input);
            });

            input.addEventListener('focusin', () => moveDatepickerInto(modal));
        });
    </script>
@endPushOnce
