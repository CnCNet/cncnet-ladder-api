export class ConfirmGate
{
    constructor()
    {
        document.querySelectorAll<HTMLInputElement>("[data-confirm-gate]").forEach((input) => this.bind(input));
    }

    private bind(input: HTMLInputElement): void
    {
        const selector = input.dataset.confirmGate;
        const button = selector ? document.querySelector<HTMLButtonElement>(selector) : null;
        if (!button) return;

        const update = () => {
            button.disabled = !this.isSatisfied(input);
        };

        input.addEventListener("input", update);
        input.addEventListener("change", update);
        window.addEventListener("pageshow", update);
        update();
    }

    private isSatisfied(input: HTMLInputElement): boolean
    {
        if (input.type === "checkbox")
        {
            return input.checked;
        }

        const expected = input.dataset.confirmGateMatch;
        if (expected !== undefined)
        {
            return input.value.trim() === expected.trim();
        }

        return input.value !== "";
    }
}
