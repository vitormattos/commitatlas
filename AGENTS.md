# CommitAtlas agent instructions

- Preserve all discovered accounts, including zero-followers and high-activity accounts. Bot detection is advisory, never a count-based exclusion.
- Keep archive observations separate from GitHub GraphQL metrics. Never infer commit counts from pushes.
- Treat missing and stale data explicitly. Do not replace known metrics with null after a failed query or silently publish an incomplete refresh as a census.
- Advance discovery/collection checkpoints only after transactional success. Keep runtime data outside source history.
- Public data is minimized; opt-out must cascade and prevent re-ingestion. Do not publish raw locations, tokens, email, or private repository details.
- Run composer lint, composer test, composer build, and test the generated JSON with real data before deployment.
- Sign off commits and use the repository owner's configured signing workflow. Do not merge external contributions or change the license without review.
