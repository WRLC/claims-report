(() => {
    const caseTypes = new Set(["local", "cls", "p2p", "ill"]);
    for (const form of document.forms) {
        const type = form.querySelector("select[name=loan_type]");
        const partner = form.querySelector("select[name=partner_name]");
        if (!type && !partner) continue;
        const email = form.querySelector("input[name=partner_email]");
        const notify = form.querySelector("input[name=partner_notify_email]");
        const confirm = form.querySelector("input[name=confirm_partner_send]");
        const caseType = () => (type?.value ?? form.dataset.caseType ?? "").toLowerCase();
        const emailForPartner = () => {
            const option = partner?.selectedOptions[0];
            const value = caseType();
            if (!partner?.value || !option || !caseTypes.has(value)) return "";
            const directoryType = value === "local" ? "cls" : value;
            return option.dataset[`${directoryType}Email`] || (value === "local" ? "" : option.dataset.partnerEmail) || "";
        };
        const syncType = () => {
            const value = caseType();
            if (type) {
                type.classList.remove("case-type-local", "case-type-cls", "case-type-p2p", "case-type-ill", "case-type-unconfirmed");
                type.classList.add("case-type-select", `case-type-${caseTypes.has(value) ? value : "unconfirmed"}`);
            }
            if (partner) partner.required = value === "cls";
        };
        const refreshContact = () => {
            if (email && !email.disabled) email.value = emailForPartner();
            if (confirm) confirm.checked = false;
        };

        syncType();
        if (type && email && !email.disabled && !email.value.trim()) email.value = emailForPartner();
        // An explicit selection replaces the old library's address. A staff member can then edit it.
        partner?.addEventListener("change", refreshContact);
        email?.addEventListener("input", () => { if (confirm) confirm.checked = false; });
        type?.addEventListener("change", () => {
            syncType();
            if (caseType() === "local") {
                if (partner) partner.value = "";
                if (notify) notify.checked = false;
            }
            refreshContact();
        });
    }
})();
