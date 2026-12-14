"""Regressão de leitura em uma cópia SQLite já servida pela aplicação.

Use o Python/Playwright e o Chrome já instalados, sem instalar dependências:
    python -P tests/browser_regression.py
    python -P tests/browser_regression.py --steps modal,ceremonies,forms

Variáveis obrigatórias: METRICS_E2E_URL, METRICS_E2E_EMAIL,
METRICS_E2E_PASSWORD e METRICS_E2E_TASK_ID (etapas tasks/modal).
A task deve estar no quadro Tarefas e a conta deve ter acesso às telas testadas.
Opcionais: METRICS_E2E_SPRINT_NUMBER, METRICS_E2E_TIMEOUT_MS (30000),
METRICS_E2E_HEADLESS (1), METRICS_E2E_CHROME_CHANNEL (chrome).
O servidor deve usar METRICS_TASKS_SOURCE=metrics e uma cópia descartável.
O roteiro permite POST somente no login e em /api/sync (leitura); os formulários nunca são enviados.
"""

import argparse
import json
import os
import re
import sys
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright


STEPS = ("tasks", "modal", "sprints", "ceremonies", "forms")


def required(name: str) -> str:
    value = os.environ.get(name, "").strip()
    if not value:
        raise ValueError(f"Defina {name} para a fixture isolada.")
    return value


class Regression:
    def __init__(self, page, base: str, task_id: str, sprint: str):
        self.page = page
        self.base = base
        self.task_id = task_id
        self.sprint = sprint
        self.passed = []
        self.violations = []
        self.task_name = ""

    def guard(self, route):
        request = route.request
        url = urlsplit(request.url)
        host = (url.hostname or "").lower()
        if host == "monday.com" or host.endswith(".monday.com"):
            self.violations.append("Requisição externa ao Monday bloqueada.")
            route.abort("blockedbyclient")
        elif (url.scheme, url.netloc) == (urlsplit(self.base).scheme, urlsplit(self.base).netloc) and request.method not in {"GET", "HEAD", "OPTIONS"} and not (request.method == "POST" and url.path in {"/login", "/api/sync"}):
            self.violations.append(f"Gravação bloqueada: {request.method} {url.path}")
            route.abort("blockedbyclient")
        else:
            route.continue_()

    def response(self, response):
        url = urlsplit(response.url)
        if response.status >= 400 and url.path.startswith("/api/"):
            self.violations.append(f"HTTP {response.status}: {url.path}")

    def goto(self, path: str):
        response = self.page.goto(self.base + path, wait_until="domcontentloaded")
        if response is None or not response.ok:
            raise AssertionError(f"Não abriu {path}: HTTP {response.status if response else 'ausente'}")
        self.dismiss_tour()

    def dismiss_tour(self):
        close = self.page.locator(".driver-popover-close-btn:visible")
        if close.count():
            close.first.click()

    def active(self, selector: str):
        root = self.page.locator(".page.active" + selector)
        expect(root).to_be_visible()
        return root

    def login(self, email: str, password: str):
        self.goto("/login")
        self.page.locator("#email").fill(email)
        self.page.locator("#password").fill(password)
        self.page.get_by_role("button", name="Entrar", exact=True).click()
        self.page.wait_for_url(lambda url: urlsplit(url).path != "/login")
        self.dismiss_tour()
        expect(self.page.locator(".page.active")).to_be_visible()
        expect(self.page.locator("#page-settings")).to_have_attribute("data-tasks-source", "metrics")
        self.passed.append("login e fonte Metrics")

    def fixture_task(self):
        if self.task_name:
            return
        response = self.page.request.get(self.base + f"/api/tasks/{self.task_id}")
        if not response.ok:
            raise AssertionError(f"Task da fixture indisponível: HTTP {response.status}")
        payload = response.json()
        task = payload.get("task", payload)
        if str(task["id"]) != self.task_id or task["board"] != "tarefas":
            raise AssertionError("METRICS_E2E_TASK_ID deve identificar uma task do quadro Tarefas.")
        self.task_name = task["name"]

    def assert_modal(self):
        dialog = self.page.locator("#item-modal[open]")
        expect(dialog).to_be_visible()
        expect(dialog.locator(".td-crumbs code")).to_have_text("#" + self.task_id)
        expect(dialog.locator(".td-title")).to_contain_text(self.task_name)
        expect(dialog.locator('[data-task-section="fields"]')).to_be_visible()
        dialog.get_by_role("button", name="Fechar", exact=True).click()
        expect(dialog).not_to_be_visible()

    def tasks(self):
        self.fixture_task()
        self.goto("/tarefas")
        root = self.active("#page-raw")
        expect(self.page).to_have_url(re.compile(r"/tarefas(?:[?#].*)?$"))
        first_tab = root.get_by_role("tablist").get_by_role("tab").first
        expect(first_tab).to_contain_text("Visão 360°")
        expect(first_tab).to_have_attribute("aria-selected", "true")
        expect(root.locator("#kb-board, #kb-new")).to_have_count(0)
        root.get_by_role("button", name=re.compile("Tabela")).click()
        expect(root.locator("#kb-body")).not_to_contain_text("Carregando")
        root.locator("#kb-f-search").fill(self.task_name)
        task = root.locator(f'#kb-body [data-open="{self.task_id}"]')
        expect(task).to_be_visible()
        expect(root.locator("#kb-error")).not_to_be_visible()
        task.click()
        self.assert_modal()

    def modal(self):
        self.fixture_task()
        self.goto(f"/tarefas?task={self.task_id}")
        self.active("#page-raw")
        self.assert_modal()

    def sprints(self):
        self.goto("/sprints")
        root = self.active("#page-sprint")
        listing = root.locator("#sprint-list")
        expect(listing).to_be_visible()
        buttons = listing.locator('[data-action="open"][data-number]')
        button = listing.locator(f'[data-action="open"][data-number="{self.sprint}"]') if self.sprint else buttons.first
        expect(button).to_be_visible()
        number = button.get_attribute("data-number")
        if not number or not number.isdecimal():
            raise AssertionError("A lista não informou o número da sprint do olhinho.")
        button.click()
        detail = root.locator("[data-sprint-detail]")
        expect(detail).to_be_visible()
        expect(listing).not_to_be_visible()
        expect(self.page).to_have_url(re.compile(rf"/sprints/{number}(?:[?#].*)?$"))
        expect(root.locator("#sprintSel")).to_have_value(number)
        detail.locator(".sl-back").click()
        expect(listing).to_be_visible()
        expect(detail).not_to_be_visible()
        expect(self.page).to_have_url(re.compile(r"/sprints(?:[?#].*)?$"))

    def ceremonies(self):
        for slug, root_id, content_selector, error_id, api in (
            ("planning", "page-planning", "#pp-history:visible, #pp-table-view:visible", "planning-error", "/api/planning"),
            ("daily-scrum", "page-daily-scrum", "#daily-macro:visible", "daily-error", "/api/daily"),
            ("sprint-review", "page-sprint-review", "#rv-history:visible, #rv-room:visible", "review-error", "/api/review"),
            ("sprint-retrospective", "page-sprint-retrospective", "#rt-history:visible, #rt-room:visible", "retro-error", "/api/retro"),
        ):
            with self.page.expect_response(lambda response: urlsplit(response.url).path == api and response.request.method == "GET") as loaded:
                self.goto("/" + slug)
            if not loaded.value.ok:
                raise AssertionError(f"Cerimônia {slug}: HTTP {loaded.value.status}")
            root = self.active("#" + root_id)
            content = root.locator(content_selector).first
            expect(content).to_be_visible()
            expect(content).not_to_have_text(re.compile(r"^Carregando", re.I))
            expect(root.locator("#" + error_id)).not_to_be_visible()

    def forms(self):
        self.goto("/bombeiro")
        opener = self.page.locator(".page.active").get_by_role("button", name=re.compile("Novo Ticket"))
        for kind in ("support", "feature"):
            opener.click()
            dialog = self.page.locator("dialog.nt-modal[open]")
            expect(dialog).to_be_visible()
            dialog.locator(f'button[data-kind="{kind}"]').click()
            form = dialog.locator("form.nt-form")
            expect(form).to_be_visible()
            expect(form.locator('[name="title"]')).to_be_visible()
            expect(form.locator('[type="submit"]')).to_be_enabled()
            dialog.get_by_role("button", name="Fechar", exact=True).click()
            expect(dialog).not_to_be_visible()
        for form in ("demanda", "suporte", "roadmap"):
            self.goto("/formularios/" + form)
            expect(self.page.locator("h1")).to_have_text(re.compile(r"\S"))
            fields = self.page.locator('form[method="POST"]')
            expect(fields).to_be_visible()
            expect(fields).to_have_attribute("action", re.compile(r"/formularios/" + form + r"$"))
            expect(fields.locator('[name="_token"]')).to_have_count(1)
            expect(fields.locator('[name="title"]')).to_be_visible()
            expect(fields.locator('[type="submit"]')).to_be_enabled()

    def run(self, steps):
        for step in steps:
            self.dismiss_tour()
            getattr(self, step)()
            self.passed.append(step)
            if self.violations:
                raise AssertionError("; ".join(self.violations))


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--steps", default=",".join(STEPS), help="Etapas separadas por vírgula; o login sempre roda primeiro.")
    args = parser.parse_args()
    regression = None
    password = ""
    try:
        steps = [step.strip() for step in args.steps.split(",") if step.strip()]
        if not steps or any(step not in STEPS for step in steps):
            raise ValueError("Etapas válidas: " + ",".join(STEPS))
        base = required("METRICS_E2E_URL").rstrip("/")
        parsed = urlsplit(base)
        if parsed.scheme not in {"http", "https"} or not parsed.netloc or parsed.path or parsed.query or parsed.fragment or parsed.username:
            raise ValueError("METRICS_E2E_URL deve conter somente a origem HTTP(S), sem credenciais.")
        email = required("METRICS_E2E_EMAIL")
        password = required("METRICS_E2E_PASSWORD")
        task_id = required("METRICS_E2E_TASK_ID") if {"tasks", "modal"}.intersection(steps) else ""
        sprint = os.environ.get("METRICS_E2E_SPRINT_NUMBER", "")
        if (task_id and not task_id.isdecimal()) or (sprint and not sprint.isdecimal()):
            raise ValueError("Os IDs da fixture e o número da sprint devem ser numéricos.")
        with sync_playwright() as playwright:
            browser = playwright.chromium.launch(channel=os.environ.get("METRICS_E2E_CHROME_CHANNEL", "chrome"), headless=os.environ.get("METRICS_E2E_HEADLESS", "1") != "0")
            try:
                context = browser.new_context(service_workers="block", locale="pt-BR", viewport={"width": 1440, "height": 1000})
                timeout = int(os.environ.get("METRICS_E2E_TIMEOUT_MS", "30000"))
                context.set_default_timeout(timeout)
                expect.set_options(timeout=timeout)
                context.add_init_script("localStorage.setItem('sprint-metrics-tour-metrics-v1', '1')")
                page = context.new_page()
                regression = Regression(page, base, task_id, sprint)
                context.route("**/*", regression.guard)
                page.on("response", regression.response)
                page.on("pageerror", lambda error: regression.violations.append("JavaScript: " + str(error)))
                regression.login(email, password)
                regression.run(steps)
            finally:
                browser.close()
        print(json.dumps({"result": "passed", "steps": regression.passed}, ensure_ascii=True))
        return 0
    except Exception as error:
        message = str(error).replace(password, "<redacted>") if password else str(error)
        print(json.dumps({"result": "failed", "passed": regression.passed if regression else [], "violations": regression.violations if regression else [], "error": message}, ensure_ascii=True))
        return 1


if __name__ == "__main__":
    sys.exit(main())
