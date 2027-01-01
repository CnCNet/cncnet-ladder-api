/**
 * Live vote counts on the map poll voting page. The form works without this.
 */
export class MapPoll
{
    constructor()
    {
        document.querySelectorAll<HTMLFormElement>("form[data-map-poll]").forEach((form) => this.bind(form));
    }

    private bind(form: HTMLFormElement): void
    {
        form.addEventListener("change", (event) => {
            const box = event.target;
            if (!(box instanceof HTMLInputElement) || box.type !== "checkbox") return;

            if (box.checked)
            {
                this.clearOpposite(form, box);
            }
            this.update(form);
        });

        // The browser may restore checked boxes when the user comes back to the page.
        window.addEventListener("pageshow", () => this.update(form));
        this.update(form);
    }

    private clearOpposite(form: HTMLFormElement, box: HTMLInputElement): void
    {
        const opposite = box.name === "likes[]" ? "dislikes[]" : "likes[]";
        const other = form.querySelector<HTMLInputElement>(`input[name="${opposite}"][value="${box.value}"]`);
        if (other) other.checked = false;
    }

    private update(form: HTMLFormElement): void
    {
        form.querySelectorAll<HTMLElement>("[data-map-poll-left]").forEach((counter) => {
            const boxes = Array.from(form.querySelectorAll<HTMLInputElement>(`input[name="${counter.dataset.mapPollLeft}[]"]`));
            const left = Number(counter.dataset.limit) - boxes.filter((box) => box.checked).length;

            counter.textContent = String(Math.max(0, left));
            boxes.forEach((box) => {
                box.disabled = !box.checked && left <= 0;
            });
        });
    }
}
