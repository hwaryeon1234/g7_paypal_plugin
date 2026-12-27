# Changelog

이 프로젝트의 모든 주요 변경 사항은 이 파일에 기록됩니다.
형식은 [Keep a Changelog](https://keepachangelog.com/ko/1.1.0/) 를 따르며, [Semantic Versioning](https://semver.org/lang/ko/) 을 준수합니다.

## [2.5.0] - 2026-12-27

### Added

- 개인결제(결제 링크)를 PayPal 로 받고 돌려줄 수 있습니다. 이커머스 1.5.0 이상에서 쇼핑몰 설정의 「개인결제」 탭 결제수단에 PayPal 을 넣으면 됩니다. 부분환불(180일 이내)도 됩니다
- 개인결제는 쇼핑몰 기본 통화로 청구되므로, 기본 통화가 원화인 쇼핑몰의 개인결제 화면에는 PayPal 이 나오지 않습니다
- 개인결제로 기록되지 않은 PayPal 결제(보류됐다가 뒤늦게 완료된 결제, 응답을 받지 못한 결제)는 웹훅을 받으면 자동으로 환불합니다

### Fixed

- 교환·반품 추가결제에서 PayPal 결제를 시작하지 못하면 안내 없이 「결제 진행 중」에 멈추던 문제 — 이제 신청서 화면에 사유를 보여 줍니다

## [2.4.0] - 2026-11-29

### Changed

- 결제 완료, 결제 실패, 결제 취소 뒤 돌아가는 화면 주소가 그누보드7 환경설정의 「사용자 화면 URL」을 따릅니다. 비워 두면 지금처럼 사이트 주소입니다. 교환·반품 추가결제를 PayPal 에서 취소했을 때 돌아가는 신청서 화면도 같습니다
- PayPal 이 서버로 돌려보내는 복귀·취소 주소와 웹훅 주소는 그대로 사이트 주소입니다
- 필요한 그누보드7 코어 버전이 7.2.0 이상으로 올라갔습니다

## [2.3.1] - 2026-11-11

### Added

- 쉬운 설명서(저장소의 GUIDE.md) — 설치, PayPal 키 받기, 웹훅 등록, 테스트 결제, 실결제 전환, 자주 묻는 질문을 순서대로 안내합니다
- PayPal 설정 화면 맨 아래에 「도움이 필요하세요?」 칸 — 설명서 보기·문제 알리기 버튼
- GitHub 이슈 양식(문제 알리기·질문/제안) — 버전, 모드, 오류 코드를 빠짐없이 받을 수 있게 칸을 나눴습니다

## [2.3.0] - 2026-11-04

### Added

- 보류 결제 자동 확인 — PayPal 이 보류(PENDING)한 결제를 매시간 다시 조회해 결제완료·실패로 정리합니다. 웹훅을 놓쳐도 주문이 결제대기에 멈추지 않습니다(서버 크론에 schedule:run 이 등록돼 있어야 합니다. 바로 돌리려면 php artisan g7plus-paypal:reconcile-pending)
- 관리자 주문 상세 PayPal 패널 확장 — 모드, PayPal 주문 ID, 캡처 상태, PayPal 수수료, 정산 예정액, 판매자 보호, 구매자 PayPal 계정, 환불·차지백 기록, PayPal 거래 바로가기
- README 에 자주 묻는 질문·정기 작업 안내·문제 해결 항목 추가

### Fixed

- 웹훅 처리 중 일시 오류(동시 처리·PayPal 연결 실패·5xx)에도 200 으로 답해 PayPal 이 다시 보내지 않던 문제 — 이제 503 으로 답해 재전송을 받습니다
- 주문 처리 락(30초)이 PayPal 왕복 최악 시간보다 짧아 같은 주문이 동시에 처리될 수 있던 문제 — 120초로 늘렸습니다

## [2.2.2] - 2026-11-04

### Fixed

- 보류(PENDING) 캡처가 있는 주문을 관리자가 취소한 뒤 PayPal 이 캡처를 완료하면, 고객 돈이 그대로 남던 문제 — 이제 자동으로 환불합니다
- 구매자가 승인한 뒤 운영자가 그 통화를 「PayPal 결제 허용 통화」에서 빼면 결제가 캡처되지 않거나 환불되던 문제 — 허용 통화는 결제를 시작할 때만 확인합니다(클레임 추가결제 포함)
- 보류 캡처가 있는 주문에서 다시 결제하기를 누르면 두 번째 PayPal 주문이 만들어질 수 있던 문제 — 「결제를 처리하는 중입니다」 안내로 막습니다
- PayPal 환불 웹훅(`PAYMENT.CAPTURE.REFUNDED`)이 주문을 찾지 못해 결제행에 기록되지 않던 문제 — 환불 요청에 주문번호를 함께 보냅니다
- 결제창 닫힘 보고 API 가 주문 소유자 확인 전에 「이미 결제됨」 여부를 응답하던 문제 — 소유 확인을 먼저 합니다

## [2.2.1] - 2026-10-31

### Changed

- 일본어 언어팩을 전용 저장소 [hwaryeon1234/g7_paypal_plugin_ja](https://github.com/hwaryeon1234/g7_paypal_plugin_ja) 로 옮겼습니다 — 관리자 > 언어팩 > 설치 > GitHub 탭에 저장소 주소를 넣어 설치합니다(2.2.0 의 zip 내려받기 방식은 더 쓰지 않습니다)
- 두 저장소의 문구 키가 맞는지 GitHub Actions(`ja-pack-check`)로 푸시마다 대조합니다

## [2.2.0] - 2026-10-31

### Added

- 일본어 언어팩(`g7plus-plugin-g7plus-paypal-ja`) — 저장소 `lang-pack/` 에 원본을 두고, Release 마다 zip 으로 자동 첨부합니다. 이 주소의 zip 을 내려받아 관리자 > 언어팩 > 설치 > ZIP 업로드 탭에 올리거나, 서버에서 `php artisan language-pack:install https://github.com/hwaryeon1234/g7_paypal_plugin/releases/latest/download/g7plus-plugin-g7plus-paypal-ja.zip --source=url` 로 설치합니다 (`https://github.com/hwaryeon1234/g7_paypal_plugin/releases/latest/download/g7plus-plugin-g7plus-paypal-ja.zip`)

### Changed

- 결제수단 이름·설명이 ko·en 외의 언어(일본어 등)도 설치된 언어팩에서 채워지도록 변경
- 개발자(벤더) 표시를 `Hwaryeon` 으로 변경 — 플러그인 식별자(`g7plus-paypal`)는 그대로입니다

## [2.1.0] - 2026-10-31

### Added

- 클레임(교환·반품) 추가결제를 PayPal 로 받기 — 이커머스 클레임 정책의 추가결제 수단에 `paypal` 을 넣으면 신청서 화면에서 PayPal 로 결제합니다. 캡처 전에 PayPal 주문의 결제번호·금액·통화를 대조하고, 어긋나거나 보류(PENDING)되면 돌려준 뒤 실패로 끝냅니다
- 클레임 추가결제 환급(신청 철회·차액 정산)과 승인 뒤 거절 시 보상 환불
- 설정 화면 「연결 테스트」 — 저장된 키로 PayPal 인증을 실제로 해 보고, Webhook ID 로 등록 주소·구독 이벤트가 이 사이트와 맞는지 점검합니다

## [2.0.1] - 2026-10-30

### Fixed

- 환불 실패 사유가 `PayPal 환불에 실패했습니다. (NOT_CONFIGURED)` 처럼 코드로만 보이던 문제 — 키 미설정·인증 실패·연결 실패는 원인과 조치 방법을 그대로 안내

## [2.0.0] - 2026-10-30

### Changed

- 플러그인 식별자를 `hwaryeon-paypal` 에서 `g7plus-paypal` 로 변경 (네임스페이스 `Plugins\G7plus\Paypal`, 벤더 `g7plus`) — 그누보드7 은 식별자가 다르면 다른 플러그인으로 인식하므로, 1.x 를 설치한 사이트는 기존 플러그인을 삭제하고 새로 설치한 뒤 PayPal 키·허용 통화를 다시 입력해야 합니다. 결제수단 id(`paypal`)와 PG id(`paypal`)는 그대로라 기존 PayPal 주문의 환불은 새 플러그인이 처리합니다
- 발행 훅 이름 접두사 변경: `hwaryeon-paypal.payment.*` → `g7plus-paypal.payment.*`
- API·콜백 주소 변경: `/plugins/g7plus-paypal/...`, `/api/plugins/g7plus-paypal/...` — PayPal 개발자 대시보드의 웹훅 URL 을 새 주소로 바꿔야 합니다

## [1.0.2] - 2026-10-30

### Added

- `plugin.json` 에 `github_url`·`github_changelog_url` — 관리자 화면 GitHub 설치·업데이트 감지(GitHub Release 기준) 지원

### Changed

- README 설치 안내를 관리자 화면 GitHub 설치·업데이트 기준으로 변경

## [1.0.1] - 2026-10-30

### Fixed

- 도시(city)가 없는 배송지(국내식 주소 입력)에서 PayPal 주문 생성이 `CITY_REQUIRED` 로 실패하던 문제 — 도시가 없으면 배송지를 싣지 않는다
- PayPal 이 배송지 필드를 거절하면(오류 field 경로 `/shipping` 또는 주소 관련 issue) 배송지 없이 재시도하도록 판정 확대

### Changed

- 체크아웃 결제 오류 안내창에 서버·PayPal 오류 코드를 함께 표시 (예: `(CITY_REQUIRED)`)

## [1.0.0] - 2026-10-30

### Added

- PayPal Checkout(Orders v2) 연동 — 서버가 주문 청구액으로 PayPal 주문을 만들고, 승인 후 복귀 시 서버가 캡처
- 이커머스 결제수단 `paypal` 등록 (PG 고정, 기본 비활성)
- 결제 통화별 노출 제한 — 원화(KRW) 등 PayPal 미지원 통화 제외, 관리자가 허용 통화 선택 (기본: PayPal 지원 24개 통화)
- 캡처 금액·통화·주문번호 대조, 불일치 시 자동 환불
- 웹훅 서명 검증 + `CHECKOUT.ORDER.APPROVED` / `PAYMENT.CAPTURE.COMPLETED` / `DENIED` / `REFUNDED` / `REVERSED` 처리
- 주문 취소·반품 시 PayPal 환불 (부분환불, 180일 이내)
- 카드 거절(`INSTRUMENT_DECLINED`) 시 PayPal 승인 화면으로 재안내, 보류(PENDING) 캡처 지원
- 관리자 설정 화면, 체크아웃 오류 안내창, 관리자 주문 상세 PayPal 거래 정보 패널
- 발행 훅 `hwaryeon-paypal.payment.before_create` · `after_capture` · `before_refund` · `after_refund`
