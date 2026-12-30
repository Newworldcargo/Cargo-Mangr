## Backend changes used by mobile apps

Before implementing a mobile-facing change and again before pushing it, check the current Customer, Agent and Driver staging commits using [the mobile review workflow](docs/mobile-client-review.md). Read the affected adapters, consuming screens and state handling. Review new commits before updating the recorded revisions. Report any app you could not verify. Keep older installed versions working and test the relevant authorization, payload and failure cases. Keep mobile source out of this backend repository.
