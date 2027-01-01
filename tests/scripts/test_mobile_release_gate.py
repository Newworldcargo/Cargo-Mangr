import copy
import datetime as dt
import importlib.util
from pathlib import Path
import unittest

spec = importlib.util.spec_from_file_location("gate", Path(__file__).resolve().parents[2] / "scripts/mobile-release-gate.py")
gate = importlib.util.module_from_spec(spec)
spec.loader.exec_module(gate)
WHEN = dt.datetime.now(dt.timezone.utc).isoformat()
GOOD_ID = "12345678-1234-1234-1234-123456789012"

class GateTests(unittest.TestCase):
    def setUp(self):
        self.candidate = {role: str(i+1)*40 for i,role in enumerate(gate.ROLES)}
        self.report = gate.template(self.candidate)
        self.report["drift"] = {"candidate":self.candidate["backend"],"tracked":1,"missing":[],"changed":[],"stage_only":[]}
        self.report["stagingAttestation"] = {
            "schemaVersion":1,"environment":"staging","candidate":self.candidate["backend"],"checkedAt":WHEN,
            "pendingMigrations":[],"missingSchema":[],"missingRoutes":[],
            "debugEnabled":False,"liveCollectionsEnabled":False,"providerCollectionsEnabled":False,
            "pieceChecksEnabled":True,"matchingEnabled":False,
        }
        for role, project in gate.PROJECTS.items():
            self.report["android"][role] = {
                "publication":{"schemaVersion":1,"role":role,"revision":self.candidate[role],
                    "channel":role+"-staging-qa","projectId":project,"platform":"android","publicationVerified":True,
                    "deviceVerified":False,"updateId":GOOD_ID,"runtimeVersion":"a"*40,"savedRuntime":"b"*40,
                    "savedRuntimeMatches":False,"runId":"123","checkedAt":WHEN},
                "device":{"loadedUpdateId":GOOD_ID,"installedRuntime":"a"*40,"revision":self.candidate[role],
                    "channel":role+"-staging-qa","role":role,"checkedAt":WHEN,"reviewer":"QA","evidence":"private device record"},
            }
        for key in self.report["checks"]:
            self.report["checks"][key] = {"status":"pass","reviewer":"scope owner","checkedAt":WHEN,"evidence":"private fixture"}

    def check(self, data=None, scope="production"):
        return gate.evaluate(self.candidate, self.report if data is None else data, scope)

    def test_complete_synthetic_evidence_passes_structural_check(self):
        self.assertEqual([], self.check())
        self.assertEqual([], self.check(scope="staging"))

    def test_empty_template_and_bad_payload_fail(self):
        self.assertGreater(len(self.check(gate.template(self.candidate))), 20)
        self.assertTrue(self.check([]))
        self.assertTrue(self.check({}))
        bad = dict(self.candidate, customer="123")
        self.assertTrue(gate.evaluate(bad,self.report,"staging"))

    def test_commit_drift_and_schema_fail_closed(self):
        for key, value in (("candidate","1"*39),("changed",["route.php"]),("stage_only",["legacy.php"]),("missing",["schema.php"]),("tracked",0)):
            with self.subTest(key=key):
                data = copy.deepcopy(self.report)
                data["drift"][key] = value
                self.assertTrue(any("source drift" in x for x in self.check(data)))
        for key,value in (("pendingMigrations",["m"]),("missingSchema",["count"]),("missingRoutes",["route"]),
                          ("environment","production"),("candidate","f"*40),("checkedAt","not-a-time")):
            with self.subTest(key=key):
                data = copy.deepcopy(self.report)
                data["stagingAttestation"][key] = value
                self.assertTrue(any("schema/route/migration" in x for x in self.check(data)))

    def test_payment_and_debug_flags_are_required_false(self):
        for key in ("debugEnabled","liveCollectionsEnabled","providerCollectionsEnabled"):
            for value in (True,None,0,"false"):
                with self.subTest(key=key,value=value):
                    data = copy.deepcopy(self.report)
                    data["stagingAttestation"][key] = value
                    self.assertTrue(any("safety" in x for x in self.check(data)))

    def test_publication_identity_is_strict(self):
        for role in gate.PROJECTS:
            for key,value in (("revision","f"*40),("channel",role+"-production"),("projectId","wrong"),
                               ("platform","ios"),("publicationVerified",False),("deviceVerified",True),
                               ("updateId","invalid"),("runtimeVersion","invalid"),("savedRuntimeMatches",True),
                               ("runId","0"),("checkedAt","2099-01-01T00:00:00Z")):
                with self.subTest(role=role,key=key):
                    data = copy.deepcopy(self.report)
                    data["android"][role]["publication"][key] = value
                    self.assertTrue(any(x.startswith(role+": current QA") for x in self.check(data)))

    def test_manifest_success_does_not_prove_device_install(self):
        for role in gate.PROJECTS:
            for key,value in (("loadedUpdateId","87654321-1234-1234-1234-123456789012"),("installedRuntime","b"*40),
                               ("revision","f"*40),("channel",role+"-preview"),("role","backend"),("evidence",""),
                               ("reviewer",""),("checkedAt",None)):
                with self.subTest(role=role,key=key):
                    data = copy.deepcopy(self.report)
                    data["android"][role]["device"][key] = value
                    self.assertTrue(any(x.startswith(role+": compatible installed") for x in self.check(data)))
            data = copy.deepcopy(self.report)
            data["android"][role]["device"] = {}
            self.assertTrue(self.check(data))

    def test_production_is_stricter_and_pending_cannot_pass(self):
        for key in gate.PRODUCTION_CHECKS:
            with self.subTest(key=key):
                data=copy.deepcopy(self.report)
                data["checks"][key]["status"]="pending"
                self.assertEqual([],self.check(data,"staging"))
                self.assertIn(key+": missing passing reviewed evidence",self.check(data))
        for key in gate.STAGING_CHECKS:
            data=copy.deepcopy(self.report)
            data["checks"][key]["evidence"]=" "
            self.assertTrue(self.check(data,"staging"))

if __name__ == "__main__":
    unittest.main()
