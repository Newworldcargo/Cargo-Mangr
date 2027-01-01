import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { createRequire, registerHooks } from "node:module";
import { resolve } from "node:path";
import { fileURLToPath, pathToFileURL } from "node:url";

// Local integration test only. The pinned release replay is a separate check.
// Node 24: node scripts/replay-delivery.mjs <NWC_MOBILE_FIXTURES prefix> [mobile workspace]
// Generate .manual and .signed with the "staff price" and "signed local quote"
// data sets of MobileOperationsTest on a disposable SQLite test database.
assert.ok(process.argv[2], "Supply the Laravel fixture prefix");
const require = createRequire(import.meta.url);
const root = resolve(
    process.argv[3] || fileURLToPath(new URL("../../", import.meta.url)),
);
const customer = resolve(root, "staging-customer/src");
const stageUrl = pathToFileURL(
    resolve(customer, "domain/tracking/delivery-stages.ts"),
).href;
const stages = await import(stageUrl);
const hooks = registerHooks({
    resolve(name, context, next) {
        if (name === "@/src/domain/tracking/delivery-stages")
            return { url: stageUrl, shortCircuit: true };
        if (name === "@/src/infrastructure/api/client")
            return {
                url: "data:text/javascript,export const apiClient = Object.freeze({})",
                shortCircuit: true,
            };
        return next(name, context);
    },
});
const dashboard = await import(
    pathToFileURL(
        resolve(customer, "infrastructure/laravel/customer-dashboard.ts"),
    )
);
hooks.deregister();
const states = [
    "searching",
    "assigned",
    "collected",
    "handover",
    "in_transit",
    "awaiting_customer",
];
for (const variant of ["signed", "manual"]) {
    const trace = JSON.parse(
        readFileSync(process.argv[2] + "." + variant, "utf8"),
    );
    const original = Date.now;
    try {
        Date.now = () => trace.clock;
        assert.equal(trace.steps.length, 6);
        const id = String(trace.confirmation.shipmentId);
        for (const [index, step] of trace.steps.entries()) {
            const { role, manifest, body, result, activity } = step;
            assert.ok(["agent", "driver"].includes(role));
            const { dispatchApi } = require(
                resolve(
                    root,
                    "staging-" + role,
                    "src/infrastructure/auth/dispatch.js",
                ),
            );
            const base = "/mobile/" + role + "/assignments";
            for (const lost of [false, true]) {
                let writes = 0;
                const dispatch = dispatchApi(
                    role,
                    async (url, payload, token, verb) => {
                        if (verb === "GET") {
                            assert.equal(
                                url,
                                writes
                                    ? "/mobile/" + role + "/activity?after=0"
                                    : base + "?page=1",
                            );
                            return {
                                status: 200,
                                json: { data: writes ? activity : manifest },
                            };
                        }
                        assert.equal(verb, "POST");
                        assert.equal(
                            url,
                            base + "/" + trace.assignment + "/actions",
                        );
                        assert.deepEqual(
                            JSON.parse(JSON.stringify(payload)),
                            body,
                        );
                        writes++;
                        if (lost) throw Error("Response lost after commit");
                        return { status: 200, json: { data: result } };
                    },
                );
                const list = await dispatch("fixture", {
                    kind: "list",
                    cancelled: () => false,
                });
                const item = list.find((row) => row.id === trace.assignment);
                const event = await dispatch("fixture", {
                    kind: "action",
                    action: body.action,
                    reference: trace.label,
                    item,
                });
                assert.equal(event.receipt, result.receipt);
                assert.equal(writes, 1);
            }
            const rows = stages.deliveryStages(step.stages);
            assert.equal(
                rows.find((row) => row.shipmentId === id)?.stage,
                states[index],
            );
            const status = stages.currentStage(rows, id);
            assert.equal(status.searching, index === 0);
            console.log(variant, role, body.action, status.label);
        }
        const proof = dashboard
            .pendingReceipts(trace.dashboard)
            .find((item) => item.id === trace.assignment);
        const event = await dashboard.confirmReceipt(proof, {
            post: async (url, body) => {
                assert.equal(
                    url,
                    "/api/v1/mobile/customer/assignments/" +
                        trace.assignment +
                        "/confirm",
                );
                assert.deepEqual(body, trace.confirm);
                return { data: trace.confirmation };
            },
        });
        assert.equal(event.state, "delivered");
        assert.equal(
            stages.currentStage(
                stages.deliveryStages(trace.completedDashboard.deliveryStages),
                id,
            ),
            undefined,
        );
        console.log(
            variant,
            "customer confirmed, removed from active dispatch",
        );
    } finally {
        Date.now = original;
    }
}
