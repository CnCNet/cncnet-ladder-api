import { Modal } from "bootstrap";

interface ReportState
{
    authenticated: boolean;
    login_url?: string;
    csrf_token?: string;
    can_submit?: boolean;
    reason?: string | null;
    report?: { tag: string; is_anonymous: boolean; messages_left: number; discord_url: string | null } | null;
    players?: { id: number; username: string }[];
}

interface ModerationMessage
{
    kind: string;
    body: string | null;
    created_at: string;
    status: string;
    last_error: string | null;
}

interface ModerationData
{
    reports: {
        tag: string;
        reported_player: string | null;
        reporter: { id: number; name: string | null };
        is_anonymous: boolean;
        created_at: string;
        messages: ModerationMessage[];
    }[];
    notes: ModerationMessage[];
}

/**
 * The match report control and the moderator list on the game page. All values are inserted as text.
 */
export class MatchReport
{
    private root: HTMLElement | null;
    private state: ReportState | null = null;
    private discordTimer?: number;

    constructor()
    {
        this.root = document.getElementById("matchReport");
        if (this.root)
        {
            this.bindDialog();
            this.loadState();
        }

        this.bindModeration();
    }

    private async getJson<T>(url: string): Promise<T | null>
    {
        try
        {
            const response = await fetch(url, { headers: { Accept: "application/json" }, credentials: "same-origin" });
            if (!response.ok || !this.isJson(response)) return null;

            return await response.json();
        }
        catch
        {
            return null;
        }
    }

    private isJson(response: Response): boolean
    {
        return (response.headers.get("Content-Type") ?? "").includes("json");
    }

    private find<T extends HTMLElement = HTMLElement>(selector: string): T
    {
        return this.root!.querySelector<T>(selector)!;
    }

    private async loadState(): Promise<void>
    {
        const state = await this.getJson<ReportState>(this.root!.dataset.stateUrl!);
        if (state) this.render(state);
    }

    private render(state: ReportState): void
    {
        this.state = state;
        const login = this.find<HTMLAnchorElement>("[data-report-login]");
        const button = this.find<HTMLButtonElement>("[data-report-button]");

        this.renderDiscordLink(state.report?.discord_url ?? null);
        login.classList.toggle("d-none", state.authenticated);
        button.classList.toggle("d-none", !state.authenticated);

        if (!state.authenticated)
        {
            login.href = state.login_url ?? "";
            this.find("[data-report-reason]").textContent = "";
            return;
        }

        const label = state.report ? "Add message" : "Report match";
        this.find("[data-report-label]").textContent = label;
        button.disabled = !state.can_submit;
        this.find("[data-report-title]").textContent = label;
        this.find("[data-report-submit]").textContent = this.sendLabel();
        this.find("[data-report-reason]").textContent = state.reason ?? "";

        this.root!.querySelectorAll("[data-report-new-only]").forEach((element) =>
        {
            element.classList.toggle("d-none", !!state.report);
        });

        const players = this.find<HTMLSelectElement>("[name=reported_player_id]");
        const selected = players.value;
        // Selected by default, so resetting the form returns to it.
        const placeholder = new Option("Choose a player", "", true, true);
        placeholder.disabled = true;
        players.replaceChildren(
            placeholder,
            ...(state.players ?? []).map((player) => new Option(player.username, String(player.id))),
            new Option("Not applicable", "none"),
        );
        players.value = selected;
        if (players.selectedIndex < 0) players.selectedIndex = 0;
    }

    private renderDiscordLink(url: string | null): void
    {
        const link = this.find<HTMLAnchorElement>("[data-report-discord]");
        link.classList.toggle("d-none", !url);
        link.classList.toggle("d-inline-block", !!url);
        if (url) link.href = url;
        else link.removeAttribute("href");
    }

    /** Reports are posted about once a minute, so look again for a while after sending one. */
    private waitForDiscordLink(checksLeft = 6): void
    {
        window.clearTimeout(this.discordTimer);
        if (checksLeft === 0 || !this.state?.report || this.state.report.discord_url) return;

        this.discordTimer = window.setTimeout(async () =>
        {
            await this.loadState();
            this.waitForDiscordLink(checksLeft - 1);
        }, 20000);
    }

    private bindDialog(): void
    {
        const modal = this.find("#matchReportModal");
        const tag = this.find<HTMLSelectElement>("[name=tag]");
        const message = this.find<HTMLTextAreaElement>("[name=message]");
        const player = this.find<HTMLSelectElement>("[name=reported_player_id]");

        player.addEventListener("change", () => this.clearFieldError(player));

        this.find("[data-report-button]").addEventListener("click", () =>
        {
            this.showErrors([]);
            this.find("[data-report-success]").textContent = "";
            Modal.getOrCreateInstance(modal).show();
        });

        modal.addEventListener("shown.bs.modal", () =>
        {
            (this.state?.report ? message : this.find("[name=reported_player_id]")).focus();
        });

        message.addEventListener("input", () =>
        {
            this.clearFieldError(message);
            this.updateCounter();
        });

        tag.addEventListener("change", () =>
        {
            this.clearFieldError(tag);
            this.find("[data-report-griefing]").classList.toggle("d-none", tag.value !== "griefing");
        });

        this.find<HTMLFormElement>("[data-report-form]").addEventListener("submit", (event) =>
        {
            event.preventDefault();
            this.submit();
        });
    }

    private async submit(): Promise<void>
    {
        const form = this.find<HTMLFormElement>("[data-report-form]");
        const send = this.find<HTMLButtonElement>("[data-report-submit]");
        const followUp = !!this.state?.report;

        const body: Record<string, unknown> = {
            message: this.find<HTMLTextAreaElement>("[name=message]").value,
        };

        if (!followUp)
        {
            const player = this.find<HTMLSelectElement>("[name=reported_player_id]").value;
            body.reported_player_id = player === "none" ? null : Number(player);
            body.tag = this.find<HTMLSelectElement>("[name=tag]").value;
            body.anonymous = this.find<HTMLInputElement>("[name=anonymous]").checked;
        }

        this.showErrors([]);

        const missing: Record<string, string[]> = {};
        if (!followUp && !this.find<HTMLSelectElement>("[name=reported_player_id]").value)
        {
            missing.reported_player_id = ['Choose a player, or "Not applicable".'];
        }
        if (!followUp && !body.tag) missing.tag = ["Choose a reason."];
        if (!String(body.message).trim()) missing.message = ["Describe what happened."];
        if (Object.keys(missing).length)
        {
            this.showFieldErrors(missing);
            return;
        }

        send.disabled = true;
        send.textContent = "Sending...";

        try
        {
            const response = await fetch(followUp ? this.root!.dataset.messageUrl! : this.root!.dataset.reportUrl!, {
                method: "POST",
                credentials: "same-origin",
                headers: {
                    Accept: "application/json",
                    "Content-Type": "application/json",
                    "X-CSRF-TOKEN": this.state?.csrf_token ?? "",
                },
                body: JSON.stringify(body),
            });

            if (response.status === 401 || !this.isJson(response))
            {
                this.hideDialog();
                await this.loadState();
                return;
            }

            const data = await response.json();

            if (response.ok)
            {
                this.hideDialog();
                form.reset();
                this.updateCounter();
                this.find("[data-report-griefing]").classList.add("d-none");
                this.render(data);
                this.find("[data-report-success]").textContent = "Your report was sent to the moderators.";
                this.waitForDiscordLink();
                return;
            }

            if (data.errors) this.showFieldErrors(data.errors);
            else this.showErrors([data.message || "The report could not be sent."]);

            // Someone else's tab may have reported already, or the session token expired.
            if (response.status === 409 || response.status === 419) await this.loadState();
        }
        catch
        {
            this.showErrors(["The report could not be sent. Try again."]);
        }
        finally
        {
            send.disabled = false;
            send.textContent = this.sendLabel();
        }
    }

    private sendLabel(): string
    {
        return this.state?.report ? "Send message" : "Send report";
    }

    private updateCounter(): void
    {
        const message = this.find<HTMLTextAreaElement>("[name=message]");
        this.find("[data-report-counter]").textContent = `${message.value.length} / ${message.maxLength}`;
    }

    private hideDialog(): void
    {
        Modal.getOrCreateInstance(this.find("#matchReportModal")).hide();
    }

    /** Puts each error under its field and focuses the first one; anything else goes in the box on top. */
    private showFieldErrors(errors: Record<string, string[]>): void
    {
        const general: string[] = [];
        let first: HTMLElement | null = null;

        for (const [name, messages] of Object.entries(errors))
        {
            const slot = this.root!.querySelector<HTMLElement>(`[data-report-error="${name}"]`);
            if (!slot)
            {
                general.push(...messages);
                continue;
            }

            const field = this.find(`[name=${name}]`);
            slot.textContent = messages.join(" ");
            field.classList.add("is-invalid");
            field.setAttribute("aria-invalid", "true");
            first ??= field;
        }

        if (general.length) this.showErrors(general, false);
        first?.focus();
    }

    private clearFieldError(field: HTMLElement): void
    {
        field.classList.remove("is-invalid");
        field.removeAttribute("aria-invalid");

        const slot = this.root!.querySelector(`[data-report-error="${field.getAttribute("name")}"]`);
        if (slot) slot.textContent = "";
    }

    private showErrors(errors: string[], clearFields = true): void
    {
        if (clearFields)
        {
            this.root!.querySelectorAll<HTMLElement>(".is-invalid").forEach((field) => this.clearFieldError(field));
        }

        const box = this.find("[data-report-errors]");
        box.replaceChildren(...errors.map((error) => this.element("div", error)));
        box.classList.toggle("d-none", errors.length === 0);
    }

    private bindModeration(): void
    {
        const tools = document.getElementById("adminTools");
        const list = document.getElementById("matchReportModeration");
        if (!tools || !list) return;

        tools.addEventListener("show.bs.collapse", async (event) =>
        {
            // Collapses nested inside the tools bubble the same event.
            if (event.target !== tools) return;

            const data = await this.getJson<ModerationData>(list.dataset.url!);
            if (data) this.renderModeration(list, data);
            else list.replaceChildren(this.element("p", "Match reports could not be loaded."));
        });
    }

    private renderModeration(list: HTMLElement, data: ModerationData): void
    {
        const nodes: HTMLElement[] = [this.element("h5", "Match reports")];

        if (data.reports.length === 0) nodes.push(this.element("p", "This match has not been reported."));

        for (const report of data.reports)
        {
            const card = this.element("div", "", "card card-body mb-3 text-start");
            const reporter = `${report.reporter.name ?? "Unknown"} (user #${report.reporter.id})`;
            card.append(
                this.element("strong", `${report.tag} - ${report.reported_player ?? "Not applicable"}`),
                this.element("div", `Reporter: ${reporter}${report.is_anonymous ? " - anonymous" : ""}`),
                ...report.messages.map((message) => this.moderationMessage(message)),
            );
            nodes.push(card);
        }

        for (const note of data.notes) nodes.push(this.moderationMessage(note));

        list.replaceChildren(...nodes);
    }

    private moderationMessage(message: ModerationMessage): HTMLElement
    {
        const block = this.element("div", "", "border-top mt-2 pt-2");
        const reason = message.last_error ? `: ${message.last_error}` : "";
        const when = new Date(message.created_at).toLocaleString();
        block.append(this.element("small", `${when} - ${message.status}${reason}`, "text-muted d-block"));

        const text = message.kind === "washed" ? "Game washed note" : message.body ?? "(text erased)";
        const body = this.element("div", text);
        body.style.whiteSpace = "pre-wrap";
        block.append(body);

        return block;
    }

    private element(tag: string, text: string, className = ""): HTMLElement
    {
        const element = document.createElement(tag);
        element.textContent = text;
        element.className = className;

        return element;
    }
}
