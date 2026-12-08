-- Worker identity evidence: additive metadata; historical rows remain unchanged.
ALTER TABLE worker_verifications
  ADD COLUMN submission_group CHAR(32) NULL AFTER file_path,
  ADD COLUMN evidence_kind ENUM('front','back','selfie') NULL AFTER submission_group,
  ADD COLUMN capture_method ENUM('camera_claimed','manual_upload') NULL AFTER evidence_kind,
  ADD UNIQUE KEY uq_worker_identity_group_kind (worker_id, submission_group, evidence_kind);
